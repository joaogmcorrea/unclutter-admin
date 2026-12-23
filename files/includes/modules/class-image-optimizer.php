<?php
/**
 * Módulo Imagens (otimização)
 *
 * Arquitetura de "versões paralelas" (sidecars): para cada arquivo do anexo — o
 * principal, cada sub-tamanho gerado pelo WP e o original_image, quando existe —
 * gravamos ao lado um <arquivo>.<ext> (ex.: foto-300x200.jpg.webp, foto-300x200.jpg.avif)
 * e entregamos no frontend via <picture> (AVIF → WebP → <img> original).
 *
 * Regra de ouro: o JPG/PNG/GIF original e as miniaturas do WP NUNCA são alterados
 * nem apagados pelo otimizador. Única exceção, opcional e sem perda: remoção de
 * EXIF/XMP/IPTC dos JPEGs (só segmentos de metadados, sem recompressão).
 * Desligar a entrega só para de servir os sidecars; "Remover versões otimizadas"
 * apaga os arquivos .webp/.avif gerados.
 *
 * Substitui a antiga "Conversão para WebP" do Utilities (que trocava o arquivo do
 * upload por um .webp). Anexos convertidos naquele modo são WebP comuns: só
 * recebem sidecar AVIF.
 */

if (!defined('ABSPATH')) {
    exit;
}

class WPAT_Image_Optimizer {

    const OPTION       = 'wpat_images';
    const LOG_OPTION   = 'wpat_images_log';
    const STATS_OPTION = 'wpat_images_stats';
    const FORCE_OPTION = 'wpat_images_force_since'; // início da rodada "Re-otimizar tudo" em andamento
    const META         = '_wpat_img_optimized';
    const META_EXCLUDE = '_wpat_img_exclude';

    const LOG_MAX       = 300;
    const UPLOAD_BUDGET = 20;   // segundos por anexo no upload
    const BATCH_BUDGET  = 15;   // segundos por request do lote
    const BATCH_SIZE    = 3;    // anexos por request do lote
    const REMOVE_BATCH  = 25;   // anexos por request da remoção (só unlink, é rápido)
    const SCAN_CHUNK    = 1000; // linhas por consulta na contagem
    const CANDIDATE_CHUNK = 200; // linhas por consulta na busca de candidatos do lote
    const BATCH_STATE_TTL = 600; // segundos que os contadores do lote ficam em cache entre chamadas
    const MAX_ATTEMPTS  = 2;    // execuções interrompidas por fatal antes de desistir do anexo

    /** Mimes de origem elegíveis. image/webp só recebe AVIF (ver file_formats). Nunca SVG. */
    const SOURCE_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** Formatos de saída, na ordem de processamento (WebP primeiro: é o mais rápido). */
    const FORMAT_MIMES = ['webp' => 'image/webp', 'avif' => 'image/avif'];

    /** Ordem de entrega no <picture>: o navegador usa o primeiro <source> que suporta. */
    const DELIVERY_ORDER = ['avif', 'webp'];

    private $options;
    private $log_queue = [];
    private $quality_map = [];
    private $upload_dir = null;

    /** Arquivo principal e nomes usados na exclusão pelo process_attachment em curso (vão para o meta). */
    private $meta_context = null;

    /** true enquanto NÓS chamamos wp_update_attachment_metadata (não reagir ao próprio hook). */
    private $updating_metadata = false;

    /**
     * Registro das tags <img> que já embrulhamos neste request (md5 => origem).
     * O filtro de conteúdo não enxerga o HTML em volta da <img>, então é assim
     * que evitamos <picture> dentro de <picture> quando o mesmo HTML passa de novo
     * por wp_filter_content_tags (galeria via shortcode, passe 'template' do tema de blocos).
     */
    private $wrapped_registry = [];

    private static $support_cache = null;

    public function __construct() {
        $this->maybe_migrate();
        $this->options = self::get_options();
        $this->init_hooks();
    }

    private function init_hooks() {
        // Engine: sempre registrado. Decide lá dentro: upload novo só com "otimizar no
        // upload" ligado; regeneração de um anexo que já tem sidecars refaz sempre.
        // Prioridade alta: roda depois de o WP (e outros plugins) criarem os sub-tamanhos.
        add_filter('wp_generate_attachment_metadata', [$this, 'on_generate_metadata'], 99, 3);
        add_action('delete_attachment', [$this, 'on_delete_attachment'], 10, 1);
        // Editor de imagem do WP (cortar/girar/escalar) grava um arquivo novo só via
        // wp_update_attachment_metadata — sem isto o meta seguiria dizendo "otimizado".
        add_filter('wp_update_attachment_metadata', [$this, 'on_update_metadata'], 99, 2);

        // Redimensionamento não destrutivo: o próprio WP guarda o original como
        // original_image e passa a usar uma cópia "-scaled". Independe do toggle de
        // otimização no upload.
        if (!empty($this->options['resize_enabled'])) {
            add_filter('big_image_size_threshold', [$this, 'filter_big_image_threshold'], 20);
        }

        // Lazy loading é nativo do WP desde a 5.5 — aqui só expomos quantas imagens do
        // topo carregam sem loading="lazy".
        if ($this->options['lazy_eager_count'] !== '') {
            add_filter('wp_omit_loading_attr_threshold', [$this, 'filter_eager_threshold'], 20);
        }

        // Entrega via <picture>. is_admin() já cobre admin-ajax; REST/feed/AMP são
        // checados por chamada em should_deliver() (dependem da query).
        if (!empty($this->options['delivery_picture']) && !is_admin()) {
            add_filter('wp_content_img_tag', [$this, 'filter_content_img_tag'], 99, 3);
            add_filter('wp_get_attachment_image', [$this, 'filter_attachment_image'], 99, 5);
            // wp_filter_content_tags roda na prioridade 12 nesses hooks; a 13 desfaz
            // um <picture> nosso que tenha caído dentro de outro <picture>.
            foreach (['the_content', 'the_excerpt', 'widget_text_content', 'widget_block_content'] as $hook) {
                add_filter($hook, [$this, 'unwrap_nested_pictures'], 13);
            }
        }

        // Biblioteca de mídia: "Não otimizar esta imagem", coluna e ação "Otimizar agora".
        add_filter('attachment_fields_to_edit', [$this, 'attachment_fields_to_edit'], 10, 2);
        add_filter('attachment_fields_to_save', [$this, 'attachment_fields_to_save'], 10, 2);
        if (is_admin()) {
            add_filter('manage_media_columns', [$this, 'add_media_column']);
            add_action('manage_media_custom_column', [$this, 'render_media_column'], 10, 2);
            add_filter('media_row_actions', [$this, 'media_row_actions'], 10, 2);
            add_action('admin_enqueue_scripts', [$this, 'enqueue_media_library_assets']);
        }

        // AJAX (nomes idênticos aos de assets/js/images.js e do script da biblioteca).
        add_action('wp_ajax_wpat_images_scan', [$this, 'ajax_scan']);
        add_action('wp_ajax_wpat_images_process_batch', [$this, 'ajax_process_batch']);
        add_action('wp_ajax_wpat_images_remove_all', [$this, 'ajax_remove_all']);
        add_action('wp_ajax_wpat_images_optimize_one', [$this, 'ajax_optimize_one']);
        add_action('wp_ajax_wpat_images_clear_log', [$this, 'ajax_clear_log']);
    }

    // ============================================================
    // Opções
    // ============================================================

    /**
     * Defaults da option wpat_images. A detecção de suporte (que carrega as classes
     * de editor de imagem) só roda quando $detect_support = true — get_options() só
     * pede isso se a option salva ainda não tem 'formats'.
     */
    public static function get_defaults($detect_support = true) {
        $formats = ['webp'];
        if ($detect_support) {
            $supported = self::get_supported_formats();
            if (!empty($supported['avif'])) {
                $formats[] = 'avif';
            }
        }

        return [
            'enabled'             => false,
            'formats'             => $formats,
            'quality_webp'        => 80,
            'quality_avif'        => 60,
            'optimize_thumbnails' => true,
            'resize_enabled'      => false,
            'max_dimension'       => 2560,
            'strip_exif'          => false,
            'animated_gif'        => 'skip',
            'exclude_patterns'    => '',
            'exclude_min_kb'      => 0,
            'delivery_picture'    => true,
            'lazy_eager_count'    => '',
        ];
    }

    public static function get_options() {
        $saved = get_option(self::OPTION, []);
        if (!is_array($saved)) {
            $saved = [];
        }
        $defaults = self::get_defaults(!array_key_exists('formats', $saved));
        $options  = array_merge($defaults, array_intersect_key($saved, $defaults));
        $options['formats'] = array_values(array_intersect(array_keys(self::FORMAT_MIMES), (array) $options['formats']));
        return $options;
    }

    /**
     * Valores iniciais na criação da option. Migra a antiga "Conversão para WebP"
     * do Utilities: quem tinha ligado continua otimizando no upload (agora em
     * sidecar, sem trocar o arquivo), com a mesma qualidade e o mesmo limite de tamanho.
     */
    public static function build_initial_options() {
        $options = self::get_defaults(true);
        $legacy  = get_option('wpat_utilities', []);

        if (is_array($legacy) && !empty($legacy['webp_conversion_enabled'])) {
            $options['enabled']        = true;
            $options['formats']        = ['webp'];
            $options['quality_webp']   = self::clamp_int($legacy['webp_quality'] ?? 80, 1, 100, 80);
            $options['resize_enabled'] = !empty($legacy['webp_resize_enabled']);
            $options['max_dimension']  = self::clamp_int($legacy['webp_max_dimension'] ?? 2560, 100, 8192, 2560);
        }

        return $options;
    }

    /**
     * Cria wpat_images no primeiro load depois da atualização (a ativação não roda
     * quando o plugin só é atualizado). Uma vez criada, nunca mais migra.
     */
    private function maybe_migrate() {
        if (get_option(self::OPTION, false) !== false) {
            return;
        }
        try {
            add_option(self::OPTION, self::build_initial_options());
        } catch (Throwable $e) {
            // Nunca derrubar o carregamento do plugin por causa da migração.
        }
    }

    /**
     * Sanitização do payload de wpat_save_settings (chamada pelo Core).
     */
    public static function sanitize_options($input) {
        $input = is_array($input) ? $input : [];
        $out   = [];

        $out['enabled'] = !empty($input['enabled']);

        // Checkbox desmarcado não vai no POST (e array vazio some no $.param) —
        // ausência = nenhum formato marcado.
        $formats = array_map('sanitize_key', (array) ($input['formats'] ?? []));
        $out['formats'] = array_values(array_intersect(array_keys(self::FORMAT_MIMES), $formats));

        $out['quality_webp']        = self::clamp_int($input['quality_webp'] ?? 80, 1, 100, 80);
        $out['quality_avif']        = self::clamp_int($input['quality_avif'] ?? 60, 1, 100, 60);
        $out['optimize_thumbnails'] = !empty($input['optimize_thumbnails']);
        $out['resize_enabled']      = !empty($input['resize_enabled']);
        $out['max_dimension']       = self::clamp_int($input['max_dimension'] ?? 2560, 100, 8192, 2560);
        $out['strip_exif']          = !empty($input['strip_exif']);

        $gif = sanitize_key($input['animated_gif'] ?? 'skip');
        $out['animated_gif'] = in_array($gif, ['skip', 'webp'], true) ? $gif : 'skip';

        $out['exclude_patterns'] = self::sanitize_patterns($input['exclude_patterns'] ?? '');
        $out['exclude_min_kb']   = self::clamp_int($input['exclude_min_kb'] ?? 0, 0, 102400, 0);
        $out['delivery_picture'] = !empty($input['delivery_picture']);

        // Vazio = padrão do WordPress. O collectFormData manda parseInt('') como "NaN".
        $lazy = trim((string) ($input['lazy_eager_count'] ?? ''));
        $out['lazy_eager_count'] = is_numeric($lazy) ? self::clamp_int($lazy, 0, 20, 0) : '';

        return $out;
    }

    private static function clamp_int($value, $min, $max, $default) {
        if (!is_numeric($value)) {
            return $default;
        }
        return max($min, min($max, (int) $value));
    }

    /** Uma regra por linha; linhas vazias fora; limite de 100 regras × 200 caracteres. */
    private static function sanitize_patterns($raw) {
        $lines = preg_split('/\r\n|\r|\n/', (string) $raw);
        $clean = [];
        foreach ($lines as $line) {
            $line = trim(sanitize_text_field($line));
            if ($line === '') {
                continue;
            }
            $clean[] = substr($line, 0, 200);
            if (count($clean) >= 100) {
                break;
            }
        }
        return implode("\n", $clean);
    }

    /**
     * Formatos que o servidor consegue GRAVAR (alguma implementação de editor do WP).
     * Cacheado por request: a checagem carrega as classes de editor.
     */
    public static function get_supported_formats() {
        if (self::$support_cache === null) {
            self::$support_cache = ['webp' => false, 'avif' => false];
            if (function_exists('wp_image_editor_supports')) {
                foreach (self::FORMAT_MIMES as $format => $mime) {
                    try {
                        self::$support_cache[$format] = (bool) wp_image_editor_supports(['mime_type' => $mime]);
                    } catch (Throwable $e) {
                        self::$support_cache[$format] = false;
                    }
                }
            }
        }
        return self::$support_cache;
    }

    /** GIF animado → WebP animado depende do Imagick com codec WebP (o GD só lê o 1º quadro). */
    public static function imagick_supports_animated_webp() {
        if (!extension_loaded('imagick') || !class_exists('Imagick')) {
            return false;
        }
        try {
            return (bool) Imagick::queryFormats('WEBP');
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Formatos marcados E suportados — o que o engine realmente gera. */
    private function get_active_formats() {
        $supported = self::get_supported_formats();
        $active = [];
        foreach (array_keys(self::FORMAT_MIMES) as $format) {
            if (in_array($format, $this->options['formats'], true) && !empty($supported[$format])) {
                $active[] = $format;
            }
        }
        return $active;
    }

    /**
     * Formatos entregues no <picture>: os marcados, sem checar suporte de gravação
     * (um sidecar AVIF já gerado continua válido mesmo que o servidor perca o codec).
     * Desmarcar um formato para de entregá-lo na hora, mesmo com os arquivos no disco.
     */
    private function get_delivery_formats() {
        return array_values(array_intersect(self::DELIVERY_ORDER, $this->options['formats']));
    }

    /** Mimes elegíveis para os formatos ativos (WebP de origem só faz sentido com AVIF). */
    private function eligible_mimes(array $formats) {
        if (!$formats) {
            return [];
        }
        $mimes = ['image/jpeg', 'image/png', 'image/gif'];
        if (in_array('avif', $formats, true)) {
            $mimes[] = 'image/webp';
        }
        return $mimes;
    }

    public function filter_big_image_threshold($threshold) {
        return (int) $this->options['max_dimension'];
    }

    public function filter_eager_threshold($threshold) {
        return (int) $this->options['lazy_eager_count'];
    }

    /** Config do assets/js/images.js (localizada pelo Core só na aba Imagens). */
    public static function get_js_config() {
        return [
            'batchSize' => self::BATCH_SIZE,
            'strings'   => [
                'confirmRemove' => __('Delete ALL optimized versions (.webp/.avif)? The originals are not touched and delivery goes back to the regular <img>.', 'unclutter-admin'),
                'confirmForce'  => __('Re-optimize all images with the current settings? This rebuilds the files already generated and may take quite a while.', 'unclutter-admin'),
                'confirmClear'  => __('Clear the log? The totals are not affected.', 'unclutter-admin'),
                'optimizing'    => __('Optimizing…', 'unclutter-admin'),
                'removing'      => __('Removing optimized versions…', 'unclutter-admin'),
                'paused'        => __('Paused', 'unclutter-admin'),
                'pause'         => __('Pause', 'unclutter-admin'),
                'resume'        => __('Continue', 'unclutter-admin'),
                'cancelled'     => __('Canceled. What was done is saved: "Optimize pending" picks up where it stopped.', 'unclutter-admin'),
                'finished'      => __('Done.', 'unclutter-admin'),
                'nothingToDo'   => __('Nothing pending.', 'unclutter-admin'),
                'error'         => __('Request failed. Try to continue.', 'unclutter-admin'),
                'stuck'         => __('The batch did not move forward (same images 3 times in a row). See the log.', 'unclutter-admin'),
                'forceResume'   => __('There is an unfinished "Re-optimize all" run. "Optimize pending" picks up where it stopped.', 'unclutter-admin'),
                'of'            => __('of', 'unclutter-admin'),
                'logEmpty'      => __('No entries yet.', 'unclutter-admin'),
            ],
            'statusLabels' => self::get_log_status_labels(),
        ];
    }

    public static function get_log_status_labels() {
        return [
            'ok'       => __('Optimized', 'unclutter-admin'),
            'nogain'   => __('No gain', 'unclutter-admin'),
            'skipped'  => __('Skipped', 'unclutter-admin'),
            'excluded' => __('Excluded', 'unclutter-admin'),
            'exif'     => __('EXIF removed', 'unclutter-admin'),
            'removed'  => __('Removed', 'unclutter-admin'),
            'error'    => __('Error', 'unclutter-admin'),
        ];
    }

    // ============================================================
    // Engine — upload / regeneração
    // ============================================================

    /**
     * wp_generate_attachment_metadata (p99): roda depois que o WP criou os
     * sub-tamanhos, inclusive em "Regenerar miniaturas". NUNCA pode quebrar o upload:
     * qualquer falha é registrada no log e o metadata volta intacto.
     */
    public function on_generate_metadata($metadata, $attachment_id, $context = 'create') {
        if (!is_array($metadata) || empty($metadata['file'])) {
            return $metadata;
        }
        $attachment_id = (int) $attachment_id;

        try {
            $mime = get_post_mime_type($attachment_id);

            // Upload novo: só com o toggle ligado. Anexo que já tinha sidecars (bulk
            // ou otimização anterior): refaz sempre — as miniaturas podem ter mudado
            // de nome/dimensão e os sidecars antigos não correspondem mais.
            $has_meta = $this->get_meta($attachment_id) !== null;
            $optimize = in_array($mime, $this->eligible_mimes($this->get_active_formats()), true)
                && (!empty($this->options['enabled']) || $has_meta);

            if (!$optimize) {
                // "Remover EXIF" é uma opção de privacidade: vale no upload mesmo com a
                // otimização automática desligada ou sem nenhum formato marcado.
                if (!empty($this->options['strip_exif']) && $mime === 'image/jpeg') {
                    try {
                        $metadata = $this->strip_exif_on_upload($attachment_id, $metadata);
                    } catch (Throwable $e) {
                        // Sem otimização em curso: nada de mark_failed (criaria um meta).
                    }
                    $this->flush_log();
                }
                return $metadata;
            }

            $this->raise_limits(self::UPLOAD_BUDGET);
            $result = $this->process_attachment($attachment_id, [
                'fresh'    => true,
                'deadline' => microtime(true) + self::UPLOAD_BUDGET,
                'metadata' => $metadata,
            ]);

            // A remoção de EXIF muda o tamanho dos JPEGs; devolve o metadata com os
            // 'filesize' atualizados (só as chaves de tamanho mudam).
            if (!empty($result['metadata']) && is_array($result['metadata'])) {
                $metadata = $result['metadata'];
            }
        } catch (Throwable $e) {
            /* translators: %s: error message of the caught exception */
            $this->log_entry($attachment_id, $metadata['file'], '', 0, 0, 'error', sprintf(__('Unexpected failure: %s', 'unclutter-admin'), $e->getMessage()));
            $this->mark_failed($attachment_id);
        }

        $this->flush_log();
        return $metadata;
    }

    /**
     * Só a remoção de EXIF, sem gerar versões (upload com a otimização desligada).
     * Não grava meta: quando o lote rodar, o anexo é pendente como qualquer outro e
     * a remoção repetida não muda nada (o JPEG já está limpo).
     */
    private function strip_exif_on_upload($attachment_id, array $metadata) {
        $uploads  = $this->get_upload_dir();
        $main_rel = self::normalize_rel($metadata['file']);
        if (!$uploads || $main_rel === '') {
            return $metadata;
        }
        $names = [wp_basename($main_rel)];
        if (!empty($metadata['original_image'])) {
            $names[] = wp_basename($metadata['original_image']);
        }
        if ($this->get_exclusion_reason($attachment_id, $names) !== '') {
            return $metadata; // mesma regra do process_attachment: excluída não é tocada
        }
        $dir_rel = self::rel_dirname($main_rel);
        $files   = $this->collect_attachment_files($metadata, $main_rel, $dir_rel, true);
        if ($this->strip_exif_files($attachment_id, $files, $uploads['basedir'])) {
            $metadata = $this->refresh_filesizes($metadata, $uploads['basedir'], $dir_rel);
        }
        return $metadata;
    }

    /** Remove EXIF dos JPEGs da lista (relativos ao uploads). Devolve true se algum arquivo mudou. */
    private function strip_exif_files($attachment_id, array $files, $basedir) {
        $changed = false;
        foreach ($files as $rel) {
            if (self::mime_from_path($rel) !== 'image/jpeg') {
                continue;
            }
            $abs = $basedir . '/' . $rel;
            if (!file_exists($abs)) {
                continue;
            }
            $r = $this->strip_exif_file($abs);
            if ($r['status'] === 'exif') {
                $changed = true;
                $this->log_entry($attachment_id, $rel, '', $r['before'], $r['after'], 'exif', '');
            } elseif ($r['status'] !== 'none') {
                $this->log_entry($attachment_id, $rel, '', 0, 0, $r['status'], $r['msg']);
            }
        }
        return $changed;
    }

    /**
     * wp_update_attachment_metadata (p99): o editor de imagem do WP (cortar, girar,
     * escalar, restaurar) troca o arquivo principal e/ou as miniaturas sem passar
     * pelo wp_generate_attachment_metadata. Se os arquivos não batem com o meta, os
     * sidecars antigos são apagados e o anexo volta a 'pending' para o lote.
     */
    public function on_update_metadata($data, $attachment_id) {
        if ($this->updating_metadata || !is_array($data) || empty($data['file'])) {
            return $data;
        }
        try {
            $attachment_id = (int) $attachment_id;
            $meta = $this->get_meta($attachment_id);
            if (!$meta || $meta['status'] === 'excluded') {
                return $data;
            }
            $main_rel = self::normalize_rel($data['file']);
            if ($main_rel === '') {
                return $data;
            }
            // Meta antigo (sem 'file'): o principal é sempre a 1ª chave de 'files'.
            $known = $meta['file'];
            if ($known === '' && $meta['files']) {
                reset($meta['files']);
                $known = (string) key($meta['files']);
            }
            $changed = $known !== '' && $known !== $main_rel;
            if (!$changed && $meta['files']) {
                // Mesmo principal, mas com miniatura nova (editada só a "thumbnail",
                // regeneração de miniaturas, "Incluir miniaturas" ligado depois): os
                // sidecars válidos ficam e o anexo volta a 'pending' — a retomada do
                // lote planeja só o que falta. Só os de arquivos que saíram são apagados.
                $dir_rel = self::rel_dirname($main_rel);
                $current = $this->collect_attachment_files($data, $main_rel, $dir_rel, !empty($this->options['optimize_thumbnails']));
                if (array_diff($current, array_keys($meta['files']))) {
                    $keep    = array_intersect_key($meta['files'], array_flip($current));
                    $dropped = array_diff_key($meta['files'], $keep);
                    if ($dropped) {
                        $this->remove_sidecars(['files' => $dropped]);
                    }
                    $pending = $this->build_meta('pending', $meta['formats'], $keep, '');
                    $pending['exif']   = $meta['exif'];
                    $pending['errors']  = $meta['errors']; // formato que já falhou continua 'partial'
                    $pending['attempt'] = $meta['attempt']; // não zera a guarda de crash (MAX_ATTEMPTS)
                    $this->write_meta($attachment_id, $pending);
                    $this->log_entry($attachment_id, $main_rel, '', 0, 0, 'removed', __('New thumbnails on the attachment. The image stays pending so the batch generates only what is missing.', 'unclutter-admin'));
                    $this->flush_log();
                }
                return $data;
            }
            if (!$changed) {
                return $data;
            }

            $this->remove_sidecars($meta);
            $pending = $this->build_meta('pending', $meta['formats'], [], '');
            $pending['file']  = $main_rel;
            $pending['names'] = [];
            $this->write_meta($attachment_id, $pending);
            $this->log_entry($attachment_id, $main_rel, '', 0, 0, 'removed', __('Attachment files changed (edited image?). Old versions deleted; the image stays pending for the batch.', 'unclutter-admin'));
            $this->flush_log();
        } catch (Throwable $e) {
            // Nunca atrapalhar o save do metadata.
        }
        return $data;
    }

    /**
     * Grava o metadata do WP com os 'filesize' atualizados depois da remoção de EXIF
     * no lote/"Otimizar agora" (no upload o próprio filtro devolve o metadata).
     */
    private function save_refreshed_metadata($attachment_id, $result) {
        if (empty($result['metadata']) || !is_array($result['metadata'])) {
            return;
        }
        $this->updating_metadata = true;
        try {
            wp_update_attachment_metadata((int) $attachment_id, $result['metadata']);
        } finally {
            $this->updating_metadata = false;
        }
    }

    /** Apaga os sidecars antes de o WP apagar o anexo (o meta ainda existe aqui). */
    public function on_delete_attachment($attachment_id) {
        try {
            $meta = $this->get_meta((int) $attachment_id);
            if ($meta) {
                $this->remove_sidecars($meta);
                $this->delete_meta((int) $attachment_id);
            }
        } catch (Throwable $e) {
            // Não impedir a exclusão do anexo.
        }
    }

    /** Só para codificar imagens (upload, lote, "Otimizar agora") — nunca global. */
    private function raise_limits($budget) {
        if (function_exists('wp_raise_memory_limit')) {
            wp_raise_memory_limit('image');
        }
        // Reinicia o contador do max_execution_time: o orçamento interno + uma margem
        // para a última unidade (um AVIF grande pode levar alguns segundos).
        if (function_exists('set_time_limit') && false === strpos((string) ini_get('disable_functions'), 'set_time_limit')) {
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- otimização em lote (AVIF/WebP) precisa reiniciar o max_execution_time por lote; só roda se set_time_limit não estiver desabilitada.
            @set_time_limit((int) $budget + 45);
        }
    }

    /**
     * Otimiza um anexo: plano (arquivo × formato) → EXIF → codificação com orçamento
     * de tempo → meta _wpat_img_optimized.
     *
     * $args: fresh (bool, recomeçar mesmo se estiver 'pending'), deadline (microtime),
     * metadata (array do wp_generate_attachment_metadata; senão lê do banco).
     *
     * Sempre termina gravando um status (inclusive 'skipped'/'partial') com os formatos
     * ativos — o lote depende disso para não pegar o mesmo anexo para sempre.
     */
    private function process_attachment($attachment_id, array $args) {
        try {
            return $this->run_process_attachment($attachment_id, $args);
        } finally {
            $this->meta_context = null;
        }
    }

    private function run_process_attachment($attachment_id, array $args) {
        $fresh    = !empty($args['fresh']);
        $deadline = isset($args['deadline']) ? (float) $args['deadline'] : microtime(true) + self::BATCH_BUDGET;
        $metadata = (isset($args['metadata']) && is_array($args['metadata'])) ? $args['metadata'] : wp_get_attachment_metadata($attachment_id);
        $old_meta = $this->get_meta($attachment_id);
        $formats  = $this->get_active_formats();
        $uploads  = $this->get_upload_dir();
        $result   = ['status' => '', 'metadata' => null, 'units' => 0];

        if (!$formats) {
            $result['status'] = 'skipped';
            return $result; // nada a fazer e nada mudou — o lote já recusa rodar sem formatos
        }

        $main_rel = (is_array($metadata) && !empty($metadata['file'])) ? self::normalize_rel($metadata['file']) : '';
        if ($main_rel === '' || !$uploads) {
            $this->log_entry($attachment_id, $main_rel, '', 0, 0, 'skipped', __('Attachment metadata missing or path outside the uploads folder.', 'unclutter-admin'));
            $this->write_terminal($attachment_id, $old_meta, 'skipped', 'missing', $formats);
            $result['status'] = 'skipped';
            return $result;
        }

        $dir_rel  = self::rel_dirname($main_rel);
        $main_abs = $uploads['basedir'] . '/' . $main_rel;

        // 1. Exclusões (checkbox na biblioteca ou padrão de nome).
        $names = [wp_basename($main_rel)];
        if (!empty($metadata['original_image'])) {
            $names[] = wp_basename($metadata['original_image']);
        }
        // Os nomes vão para o meta: o categorize (contagem/lote) decide a exclusão com
        // ESTA lista, senão os dois discordam e o lote reprocessa o anexo para sempre.
        $this->meta_context = ['id' => (int) $attachment_id, 'file' => $main_rel, 'names' => $names];
        $excluded_by = $this->get_exclusion_reason($attachment_id, $names);
        if ($excluded_by !== '') {
            if ($old_meta) {
                $this->remove_sidecars($old_meta);
            }
            $this->write_meta($attachment_id, $this->build_meta('excluded', $formats, [], 'excluded'));
            $this->log_entry($attachment_id, $main_rel, '', 0, 0, 'excluded', $excluded_by);
            $result['status'] = 'excluded';
            return $result;
        }

        if (!file_exists($main_abs)) {
            $this->log_entry($attachment_id, $main_rel, '', 0, 0, 'skipped', __('Main file not found on disk.', 'unclutter-admin'));
            $this->write_terminal($attachment_id, $old_meta, 'skipped', 'missing', $formats);
            $result['status'] = 'skipped';
            return $result;
        }

        // 2. GIF animado: "skip" deixa o anexo inteiro intocado.
        $gif_mode = $this->options['animated_gif'];
        if (self::mime_from_path($main_rel) === 'image/gif' && $gif_mode === 'skip' && self::is_animated_gif_file($main_abs)) {
            if ($old_meta) {
                $this->remove_sidecars($old_meta);
            }
            $this->write_meta($attachment_id, $this->build_meta('skipped', $formats, [], 'animated'));
            $this->log_entry($attachment_id, $main_rel, '', filesize($main_abs), 0, 'skipped', __('Animated GIF skipped ("Skip" setting).', 'unclutter-admin'));
            $result['status'] = 'skipped';
            return $result;
        }

        // 3. Retomar (anexo que ficou 'pending' por falta de tempo) ou recomeçar.
        $resume = !$fresh && $old_meta && $old_meta['status'] === 'pending'
            && self::same_formats($old_meta['formats'], $formats);

        if ($resume && (int) $old_meta['attempt'] >= self::MAX_ATTEMPTS) {
            // Duas execuções morreram no meio (fatal de memória/tempo, que nenhum
            // try/catch pega). Desiste para não derrubar todo lote neste anexo;
            // "Re-otimizar tudo" tenta de novo.
            $files = $old_meta['files'];
            $this->discard_unfinished($files);
            $meta = $this->build_meta('partial', $formats, $files, 'crashed');
            $meta['errors'] = (int) $old_meta['errors'] + 1;
            $this->write_meta($attachment_id, $meta);
            $this->log_entry($attachment_id, $main_rel, '', 0, 0, 'error', __('Optimization was interrupted twice (out of memory or time?). Attachment marked as partial.', 'unclutter-admin'));
            $result['status'] = 'partial';
            return $result;
        }

        if ($resume) {
            $plan    = $old_meta['files'];
            $errors  = (int) $old_meta['errors'];
            $attempt = (int) $old_meta['attempt'] + 1;
            $exif_done = !empty($old_meta['exif']);
        } else {
            if ($old_meta) {
                $this->remove_sidecars($old_meta);
            }
            $plan      = [];
            $errors    = 0;
            $attempt   = 1;
            $exif_done = false;
        }

        // 4. Arquivos do anexo (principal, sub-tamanhos do menor ao maior, original_image).
        $files = $this->collect_attachment_files($metadata, $main_rel, $dir_rel, !empty($this->options['optimize_thumbnails']));

        // 5. EXIF — antes de codificar, para o 'src' medido já ser o arquivo limpo.
        $sizes_changed = false;
        if (!empty($this->options['strip_exif']) && !$exif_done) {
            $sizes_changed = $this->strip_exif_files($attachment_id, $files, $uploads['basedir']);
            $exif_done = true;
        }

        // Retomada: arquivo que saiu da lista (ex.: "Incluir miniaturas" desmarcado
        // entre as chamadas) leva junto os sidecars já gravados — senão ficam órfãos.
        if ($resume) {
            $dropped = array_diff_key($plan, array_flip($files));
            if ($dropped) {
                $this->remove_sidecars(['files' => $dropped]);
            }
        }

        // 6. Plano: -1 = a fazer; 0 = sem sidecar (sem ganho/ignorado/erro); > 0 = bytes do sidecar.
        $min_bytes = (int) $this->options['exclude_min_kb'] * 1024;
        $anim_files = [];
        $planned_any = false;
        $new_plan = [];
        foreach ($files as $rel) {
            $abs   = $uploads['basedir'] . '/' . $rel;
            $entry = isset($plan[$rel]) && is_array($plan[$rel]) ? $plan[$rel] : [];

            if (!file_exists($abs)) {
                if ($entry) {
                    $this->remove_sidecars(['files' => [$rel => $entry]]); // retomada: sidecar sem origem
                }
                $new_plan[$rel] = ['src' => 0];
                if (!$resume) {
                    $this->log_entry($attachment_id, $rel, '', 0, 0, 'skipped', __('File not found on disk.', 'unclutter-admin'));
                }
                continue;
            }

            clearstatcache(true, $abs);
            $src_bytes = (int) filesize($abs);
            $entry['src'] = $src_bytes;

            $is_anim = false;
            if (self::mime_from_path($rel) === 'image/gif' && $gif_mode === 'webp' && self::is_animated_gif_file($abs)) {
                $is_anim = true;
                $anim_files[$rel] = true;
            }
            $file_formats = $this->file_formats($rel, $formats, $is_anim);

            if ($min_bytes > 0 && $src_bytes < $min_bytes) {
                // Retomada com o mínimo aumentado: o sidecar já gravado é descartado de verdade.
                $this->remove_sidecars(['files' => [$rel => $entry]]);
                foreach (array_keys(self::FORMAT_MIMES) as $format) {
                    if (isset($entry[$format]) || in_array($format, $file_formats, true)) {
                        $entry[$format] = 0;
                    }
                }
                if (!$resume && $file_formats) {
                    /* translators: %d: configured minimum size, in KB */
                    $this->log_entry($attachment_id, $rel, '', $src_bytes, 0, 'skipped', sprintf(__('Smaller than %d KB.', 'unclutter-admin'), (int) $this->options['exclude_min_kb']));
                }
                $new_plan[$rel] = $entry;
                continue;
            }

            foreach ($file_formats as $format) {
                if (isset($entry[$format]) && (int) $entry[$format] >= 0) {
                    continue; // já resolvido numa execução anterior (retomada)
                }
                $target_rel = $rel . '.' . $format;
                if (file_exists($uploads['basedir'] . '/' . $target_rel) && $this->is_foreign_file($target_rel)) {
                    // Nunca sobrescrever um arquivo que não é nosso (ex.: alguém subiu
                    // "foto.jpg.webp" como anexo na mesma pasta).
                    $entry[$format] = 0;
                    $this->log_entry($attachment_id, $rel, $format, $src_bytes, 0, 'skipped', __('There is already an attachment with the target file name. Not overwritten.', 'unclutter-admin'));
                    continue;
                }
                $entry[$format] = -1;
                $planned_any = true;
            }
            $new_plan[$rel] = $entry;
        }
        $plan = $new_plan;

        // 7. Pré-gravação: se o processo morrer no meio (fatal de memória), o meta já
        // lista os sidecars em andamento para remoção futura, e 'attempt' alimenta a
        // trava do passo 3.
        if ($planned_any) {
            $pre = $this->build_meta('pending', $formats, $plan, '');
            $pre['errors']  = $errors;
            $pre['attempt'] = $attempt;
            $pre['exif']    = $exif_done;
            $this->write_meta($attachment_id, $pre);
        }

        // 8. Codificação, com orçamento de tempo. Sempre faz ao menos uma unidade por
        // execução — garante progresso mesmo se uma única unidade passar do orçamento.
        $out_of_time = false;
        $units_done  = 0;
        $editor      = null;
        $editor_path = '';
        $this->begin_encoding_session();
        try {
            foreach ($plan as $rel => $entry) {
                foreach (array_keys(self::FORMAT_MIMES) as $format) {
                    if (!isset($entry[$format]) || (int) $entry[$format] !== -1) {
                        continue;
                    }
                    if ($units_done > 0 && microtime(true) >= $deadline) {
                        $out_of_time = true;
                        break 2;
                    }

                    $abs    = $uploads['basedir'] . '/' . $rel;
                    $target = $abs . '.' . $format;
                    try {
                        if (!empty($anim_files[$rel])) {
                            $r = $this->encode_animated_webp($abs, $target, (int) $this->options['quality_webp']);
                        } else {
                            $r = $this->encode_with_editor($abs, $target, $format, $editor, $editor_path);
                        }
                    } catch (Throwable $e) {
                        $r = ['ok' => false, 'bytes' => 0, 'error' => $e->getMessage()];
                    }
                    $units_done++;

                    $src_bytes = (int) $entry['src'];
                    if (!$r['ok']) {
                        if (file_exists($target)) {
                            wp_delete_file($target); // arquivo parcial de uma gravação que falhou
                        }
                        $entry[$format] = 0;
                        $errors++;
                        $this->log_entry($attachment_id, $rel, $format, $src_bytes, 0, 'error', $r['error']);
                    } elseif ($r['bytes'] >= $src_bytes) {
                        wp_delete_file($target);
                        $entry[$format] = 0;
                        $this->log_entry($attachment_id, $rel, $format, $src_bytes, $r['bytes'], 'nogain', __('No gain. Version discarded.', 'unclutter-admin'));
                    } else {
                        $entry[$format] = (int) $r['bytes'];
                        $this->log_entry($attachment_id, $rel, $format, $src_bytes, $r['bytes'], 'ok', '');
                    }
                    $plan[$rel] = $entry;
                }
            }
        } finally {
            $this->end_encoding_session();
            $editor = null;
        }

        // 9. Status final.
        if ($out_of_time) {
            $status = 'pending';
            $reason = 'time';
        } elseif (!$planned_any && !self::meta_has_sidecars($plan)) {
            $status = 'skipped';
            $reason = 'nothing';
        } else {
            $status = $errors ? 'partial' : 'optimized';
            $reason = $errors ? 'error' : '';
        }
        $meta = $this->build_meta($status, $formats, $plan, $reason);
        $meta['errors']  = $errors;
        $meta['attempt'] = 0; // terminou normalmente (inclusive 'pending' por tempo)
        $meta['exif']    = $exif_done;
        $this->write_meta($attachment_id, $meta);

        if ($out_of_time) {
            $this->log_entry($attachment_id, $main_rel, '', 0, 0, 'skipped', __('Time ran out. The rest stays pending for bulk optimization.', 'unclutter-admin'));
        }

        $result['status'] = $status;
        $result['units']  = $units_done;
        if ($sizes_changed) {
            $result['metadata'] = $this->refresh_filesizes($metadata, $uploads['basedir'], $dir_rel);
        }
        return $result;
    }

    /** Formatos aplicáveis a UM arquivo (pelo tipo dele — sub-tamanhos podem ter outro mime). */
    private function file_formats($rel, array $formats, $is_animated_gif) {
        $mime = self::mime_from_path($rel);
        if ($is_animated_gif) {
            return in_array('webp', $formats, true) ? ['webp'] : [];
        }
        if (in_array($mime, ['image/jpeg', 'image/png', 'image/gif'], true)) {
            return $formats;
        }
        if ($mime === 'image/webp') {
            return in_array('avif', $formats, true) ? ['avif'] : [];
        }
        return [];
    }

    /**
     * Lista de arquivos relativos (ao basedir de uploads) do anexo, sem repetição.
     * Ordem: principal, sub-tamanhos do menor ao maior (rápidos primeiro → mais
     * candidatos do srcset cobertos se o tempo acabar), original_image por último
     * (o maior e quase nunca entregue no frontend).
     */
    private function collect_attachment_files(array $metadata, $main_rel, $dir_rel, $include_sizes) {
        $list = [$main_rel];
        if (!$include_sizes) {
            return $list;
        }

        $sizes = [];
        if (!empty($metadata['sizes']) && is_array($metadata['sizes'])) {
            foreach ($metadata['sizes'] as $size) {
                if (empty($size['file'])) {
                    continue;
                }
                $rel = $dir_rel . wp_basename($size['file']);
                $sizes[$rel] = (int) ($size['width'] ?? 0);
            }
        }
        asort($sizes);
        foreach (array_keys($sizes) as $rel) {
            if (!in_array($rel, $list, true)) {
                $list[] = $rel;
            }
        }

        if (!empty($metadata['original_image'])) {
            $rel = $dir_rel . wp_basename($metadata['original_image']);
            if (!in_array($rel, $list, true)) {
                $list[] = $rel;
            }
        }
        return $list;
    }

    /**
     * Durante a codificação: (a) wp_editor_set_quality devolve a NOSSA qualidade — no
     * WP 6.1+ get_output_format() chama set_quality() de novo ao converter de mime e
     * descartaria o set_quality explícito; (b) image_editor_output_format neutro, para
     * nenhum mapeamento (do core ou de plugin, ex.: jpeg→avif) trocar a extensão do
     * destino; (c) wp_image_editors troca o editor Imagick pela subclasse que remove
     * metadados também no save sem redimensionamento.
     */
    private function begin_encoding_session() {
        $this->quality_map = [
            'image/webp' => (int) $this->options['quality_webp'],
            'image/avif' => (int) $this->options['quality_avif'],
        ];
        add_filter('wp_editor_set_quality', [$this, 'filter_editor_quality'], PHP_INT_MAX, 2);
        add_filter('image_editor_output_format', [$this, 'filter_neutral_output_format'], PHP_INT_MAX);
        add_filter('wp_image_editors', [$this, 'filter_image_editors'], PHP_INT_MAX);
    }

    private function end_encoding_session() {
        remove_filter('wp_editor_set_quality', [$this, 'filter_editor_quality'], PHP_INT_MAX);
        remove_filter('image_editor_output_format', [$this, 'filter_neutral_output_format'], PHP_INT_MAX);
        remove_filter('wp_image_editors', [$this, 'filter_image_editors'], PHP_INT_MAX);
        $this->quality_map = [];
    }

    public function filter_editor_quality($quality, $mime_type = '') {
        return isset($this->quality_map[$mime_type]) ? $this->quality_map[$mime_type] : $quality;
    }

    public function filter_neutral_output_format($formats) {
        return [];
    }

    public function filter_image_editors($editors) {
        // As subclasses só existem se o editor correspondente do core já foi
        // carregado (o _wp_image_editor_choose faz o require antes deste filtro).
        // Imagick: remove todos os metadados (o strip_meta do core preserva EXIF/XMP).
        // GD: converte paleta → truecolor antes de WebP/AVIF (o GD recusa paleta).
        $swap = [];
        if (class_exists('WP_Image_Editor_Imagick', false) && class_exists('WPAT_Image_Editor_Imagick')) {
            $swap['WP_Image_Editor_Imagick'] = 'WPAT_Image_Editor_Imagick';
        }
        if (class_exists('WP_Image_Editor_GD', false) && class_exists('WPAT_Image_Editor_GD')) {
            $swap['WP_Image_Editor_GD'] = 'WPAT_Image_Editor_GD';
        }
        foreach ((array) $editors as $i => $class) {
            if (isset($swap[$class])) {
                $editors[$i] = $swap[$class];
            }
        }
        return $editors;
    }

    /**
     * Uma unidade arquivo × formato via WP_Image_Editor. O editor carregado é
     * reaproveitado entre WebP e AVIF do mesmo arquivo (evita decodificar duas vezes).
     */
    private function encode_with_editor($src, $target, $format, &$editor, &$editor_path) {
        $mime = self::FORMAT_MIMES[$format];

        if (!$editor || $editor_path !== $src || !call_user_func([get_class($editor), 'supports_mime_type'], $mime)) {
            $editor = null;
            $loaded = wp_get_image_editor($src, ['output_mime_type' => $mime]);
            if (is_wp_error($loaded)) {
                return ['ok' => false, 'bytes' => 0, 'error' => $loaded->get_error_message()];
            }
            if (!call_user_func([get_class($loaded), 'supports_mime_type'], $mime)) {
                /* translators: %s: output format (WEBP or AVIF) */
                return ['ok' => false, 'bytes' => 0, 'error' => sprintf(__('No image editor on this server can write %s.', 'unclutter-admin'), strtoupper($format))];
            }
            // Sub-tamanhos e "-rotated" já saem com orientação 1; o original_image pode
            // ter EXIF Orientation ≠ 1 — sem girar os pixels, o sidecar (sem EXIF)
            // apareceria deitado.
            if (method_exists($loaded, 'maybe_exif_rotate') && self::mime_from_path($src) === 'image/jpeg') {
                $loaded->maybe_exif_rotate();
            }
            $editor      = $loaded;
            $editor_path = $src;
        }

        $editor->set_quality($this->quality_map[$mime]);
        $saved = $editor->save($target, $mime);
        // NÃO reaproveitar o editor depois de um save: o WP_Image_Editor passa a
        // tratar o arquivo recém-gravado como "o arquivo" (set_quality do GD chama
        // wp_get_webp_info nele). Se esse sidecar for descartado por "sem ganho", o
        // save do formato seguinte lê um arquivo apagado (warnings no log). O custo
        // é decodificar a origem de novo — irrelevante perto de codificar AVIF.
        $editor      = null;
        $editor_path = '';
        if (is_wp_error($saved)) {
            return ['ok' => false, 'bytes' => 0, 'error' => $saved->get_error_message()];
        }

        $path = isset($saved['path']) ? (string) $saved['path'] : '';
        if (wp_normalize_path($path) !== wp_normalize_path($target)) {
            // Algum filtro mudou o destino. Só apaga se o arquivo gravado tem cara de
            // sidecar do mesmo original — nunca um arquivo qualquer.
            if ($path !== '' && file_exists($path) && self::is_sidecar_path($path, $src)) {
                wp_delete_file($path);
            }
            return ['ok' => false, 'bytes' => 0, 'error' => __('The editor wrote to an unexpected path. Discarded.', 'unclutter-admin')];
        }

        clearstatcache(true, $target);
        $bytes = file_exists($target) ? (int) @filesize($target) : 0;
        if ($bytes <= 0) {
            // Codificador que "deu certo" mas gravou 0 byte (visto com o AVIF do GD:
            // "Encoding of color planes failed"). Sem esta checagem o arquivo vazio
            // passava no teste "menor que o original" e ficava no disco/estatística.
            /* translators: %s: output format (WEBP or AVIF) */
            return ['ok' => false, 'bytes' => 0, 'error' => sprintf(__('The server could not generate the %s (empty file).', 'unclutter-admin'), strtoupper($format))];
        }
        return ['ok' => true, 'bytes' => $bytes, 'error' => ''];
    }

    /**
     * GIF animado → WebP animado direto no Imagick (os editores do WP só lidam com o
     * 1º quadro). coalesceImages expande os quadros otimizados do GIF em quadros
     * completos, preservando delay de cada quadro e o loop.
     */
    private function encode_animated_webp($src, $target, $quality) {
        if (!self::imagick_supports_animated_webp()) {
            return ['ok' => false, 'bytes' => 0, 'error' => __('Animated GIF: Imagick with WebP unavailable. Skipped.', 'unclutter-admin')];
        }

        $info = self::gif_info(@file_get_contents($src, false, null, 0, 64 * 1024 * 1024));
        // Limite de pixels totais: coalescer um GIF enorme estoura memória/tempo do ImageMagick.
        if ($info && $info['frames'] * $info['width'] * $info['height'] > 150000000) {
            return ['ok' => false, 'bytes' => 0, 'error' => __('Animated GIF too large to convert safely. Skipped.', 'unclutter-admin')];
        }

        $image = new Imagick();
        $image->readImage($src);
        $loops = $image->getImageIterations();
        $frames = $image->coalesceImages();
        $image->clear();

        foreach ($frames as $frame) {
            $frame->stripImage(); // sidecar nunca carrega metadados
            $frame->setImageFormat('webp');
            $frame->setImageCompressionQuality($quality);
        }
        $frames->setFirstIterator();
        $frames->setImageIterations($loops);
        $frames->setOption('webp:lossless', 'false');
        $frames->setFormat('webp');
        // Blob + file_put_contents em vez de writeImages(): há builds do ImageMagick
        // (visto no Playground/WASM) em que writeImages() retorna true sem criar o
        // arquivo. Também funciona com stream wrappers, como o write_image() do core.
        $blob = $frames->getImagesBlob();
        $frames->clear();

        // Nunca aceitar um WebP ESTÁTICO no lugar de um GIF animado: o <picture>
        // trocaria a animação por uma imagem parada sem ninguém perceber. Builds sem
        // suporte a animação (libwebp sem mux) gravam só o 1º quadro — sem o bloco
        // "ANIM" no contêiner RIFF a versão é descartada e o GIF segue sendo servido.
        if (!is_string($blob) || $blob === '' || strpos(substr($blob, 0, 64), 'ANIM') === false) {
            return ['ok' => false, 'bytes' => 0, 'error' => __('The server\'s ImageMagick cannot write animated WebP (it would come out static). GIF kept.', 'unclutter-admin')];
        }
        if (@file_put_contents($target, $blob) === false) {
            return ['ok' => false, 'bytes' => 0, 'error' => __('Could not write the animated WebP.', 'unclutter-admin')];
        }

        clearstatcache(true, $target);
        $bytes = file_exists($target) ? (int) filesize($target) : 0;
        return $bytes > 0
            ? ['ok' => true, 'bytes' => $bytes, 'error' => '']
            : ['ok' => false, 'bytes' => 0, 'error' => __('Could not write the animated WebP (empty file).', 'unclutter-admin')];
    }

    /** Atualiza os 'filesize' do metadata do WP depois da remoção de EXIF. */
    private function refresh_filesizes(array $metadata, $basedir, $dir_rel) {
        if (isset($metadata['filesize']) && !empty($metadata['file'])) {
            $abs = $basedir . '/' . self::normalize_rel($metadata['file']);
            clearstatcache(true, $abs);
            if (file_exists($abs)) {
                $metadata['filesize'] = (int) filesize($abs);
            }
        }
        if (!empty($metadata['sizes']) && is_array($metadata['sizes'])) {
            foreach ($metadata['sizes'] as $name => $size) {
                if (isset($size['filesize'], $size['file'])) {
                    $abs = $basedir . '/' . $dir_rel . wp_basename($size['file']);
                    clearstatcache(true, $abs);
                    if (file_exists($abs)) {
                        $metadata['sizes'][$name]['filesize'] = (int) filesize($abs);
                    }
                }
            }
        }
        return $metadata;
    }

    // ============================================================
    // Meta, totais e log
    // ============================================================

    /**
     * Meta _wpat_img_optimized normalizado. Chaves:
     *   status  optimized|partial|pending|excluded|skipped
     *   formats formatos ativos quando o anexo foi processado
     *   updated timestamp
     *   reason  '', time, error, crashed, missing, animated, nothing, excluded
     *   errors  unidades que falharam; attempt execuções iniciadas sem terminar
     *   exif    true se a remoção de EXIF já rodou
     *   files   { "<relativo ao uploads>": { src: bytes, webp: bytes|0|-1, avif: bytes|0|-1 } }
     *           > 0 = sidecar existe; 0 = sem sidecar; -1 = em andamento
     *   file    arquivo principal quando foi processado (detecta edição no editor do WP)
     *   names   nomes usados na exclusão por padrão (o categorize usa os mesmos)
     * 'file' e 'names' são preenchidos pelo write_meta.
     */
    private function build_meta($status, array $formats, array $files, $reason) {
        return [
            'status'  => $status,
            'formats' => array_values($formats),
            'updated' => time(),
            'reason'  => (string) $reason,
            'errors'  => 0,
            'attempt' => 0,
            'exif'    => false,
            'files'   => $files,
        ];
    }

    private function normalize_meta($meta) {
        if (!is_array($meta)) {
            return null;
        }
        $base = $this->build_meta('pending', [], [], '') + ['file' => '', 'names' => []];
        $meta = array_merge($base, array_intersect_key($meta, $base));
        $meta['formats'] = array_values(array_intersect(array_keys(self::FORMAT_MIMES), (array) $meta['formats']));
        $meta['files']   = is_array($meta['files']) ? $meta['files'] : [];
        $meta['updated'] = (int) $meta['updated'];
        $meta['file']    = is_string($meta['file']) ? $meta['file'] : '';
        $meta['names']   = array_values(array_filter((array) $meta['names'], 'is_string'));
        return $meta;
    }

    private function get_meta($attachment_id) {
        return $this->normalize_meta(get_post_meta((int) $attachment_id, self::META, true));
    }

    /** Toda gravação passa por aqui: os totais acompanham exatamente o que está no meta. */
    private function write_meta($attachment_id, array $meta) {
        $old = $this->get_meta($attachment_id);
        $ctx = $this->meta_context;
        if ($ctx && $ctx['id'] === (int) $attachment_id) {
            $meta['file']  = $ctx['file'];
            $meta['names'] = $ctx['names'];
        }
        // Gravações fora do process_attachment (checkbox de exclusão, falha) mantêm
        // os valores anteriores.
        if (!array_key_exists('file', $meta)) {
            $meta['file'] = ($old && $old['file'] !== '')
                ? $old['file']
                : self::normalize_rel((string) get_post_meta((int) $attachment_id, '_wp_attached_file', true));
        }
        if (!array_key_exists('names', $meta)) {
            $meta['names'] = $old ? $old['names'] : [];
        }
        $this->apply_stats_delta($old, $meta);
        update_post_meta((int) $attachment_id, self::META, $meta);
    }

    private function delete_meta($attachment_id) {
        $old = $this->get_meta($attachment_id);
        $this->apply_stats_delta($old, null);
        delete_post_meta((int) $attachment_id, self::META);
    }

    /** Estado terminal sem sidecars novos (os antigos são apagados). */
    private function write_terminal($attachment_id, $old_meta, $status, $reason, array $formats) {
        if ($old_meta) {
            $this->remove_sidecars($old_meta);
        }
        $this->write_meta($attachment_id, $this->build_meta($status, $formats, [], $reason));
    }

    /**
     * Exceção inesperada no meio do processamento: grava um estado terminal ('partial')
     * mantendo a lista de arquivos (para os sidecars continuarem removíveis). Sem isto,
     * o lote pegaria o mesmo anexo para sempre.
     */
    private function mark_failed($attachment_id) {
        try {
            $old = $this->get_meta($attachment_id);
            $files = $old ? $old['files'] : [];
            $this->discard_unfinished($files);
            $meta = $this->build_meta('partial', $this->get_active_formats(), $files, 'exception');
            $meta['errors'] = ($old ? (int) $old['errors'] : 0) + 1;
            $this->write_meta($attachment_id, $meta);
        } catch (Throwable $e) {
            // último recurso: nada
        }
    }

    /** Entradas -1 (em andamento) viram 0 e o arquivo parcial, se houver, é apagado. */
    private function discard_unfinished(array &$files) {
        $uploads = $this->get_upload_dir();
        foreach ($files as $rel => $entry) {
            foreach (array_keys(self::FORMAT_MIMES) as $format) {
                if (isset($entry[$format]) && (int) $entry[$format] === -1) {
                    if ($uploads && self::is_safe_rel($rel)) {
                        $path = $uploads['basedir'] . '/' . $rel . '.' . $format;
                        if (file_exists($path)) {
                            wp_delete_file($path);
                        }
                    }
                    $files[$rel][$format] = 0;
                }
            }
        }
    }

    /**
     * Apaga os sidecars listados no meta (bytes > 0 ou -1 em andamento). Só remove
     * nomes "<arquivo do anexo>.webp|.avif" — nunca um arquivo que não geramos.
     */
    private function remove_sidecars(array $meta) {
        $uploads = $this->get_upload_dir();
        if (!$uploads) {
            return 0;
        }
        $removed = 0;
        foreach ($meta['files'] as $rel => $entry) {
            if (!is_array($entry) || !self::is_safe_rel($rel)) {
                continue;
            }
            $src = $uploads['basedir'] . '/' . $rel;
            foreach (array_keys(self::FORMAT_MIMES) as $format) {
                if (empty($entry[$format])) {
                    continue; // 0 = nunca gravamos (sem ganho / ignorado / arquivo alheio)
                }
                $path = $src . '.' . $format;
                if (file_exists($path) && self::is_sidecar_path($path, $src)) {
                    wp_delete_file($path);
                    clearstatcache(true, $path);
                    if (!file_exists($path)) {
                        $removed++;
                    }
                }
            }
        }
        return $removed;
    }

    /**
     * Totais de UM meta: arquivos com pelo menos um sidecar, nº de sidecars, bytes
     * antes (original) e depois (o MENOR sidecar de cada arquivo — o que um navegador
     * com suporte a ambos baixa). É uma estimativa da economia na entrega.
     */
    public static function meta_totals($meta) {
        $totals = ['sources' => 0, 'sidecars' => 0, 'before' => 0, 'after' => 0];
        if (!is_array($meta) || empty($meta['files']) || !is_array($meta['files'])) {
            return $totals;
        }
        foreach ($meta['files'] as $entry) {
            $best = 0;
            $count = 0;
            foreach (array_keys(self::FORMAT_MIMES) as $format) {
                $bytes = isset($entry[$format]) ? (int) $entry[$format] : 0;
                if ($bytes > 0) {
                    $count++;
                    $best = $best ? min($best, $bytes) : $bytes;
                }
            }
            if ($count) {
                $totals['sources']++;
                $totals['sidecars'] += $count;
                $totals['before']   += (int) ($entry['src'] ?? 0);
                $totals['after']    += $best;
            }
        }
        return $totals;
    }

    private static function meta_has_sidecars(array $files) {
        return self::meta_totals(['files' => $files])['sidecars'] > 0;
    }

    public static function get_stats() {
        $stats = get_option(self::STATS_OPTION, []);
        $base  = ['sources' => 0, 'sidecars' => 0, 'before' => 0, 'after' => 0];
        if (!is_array($stats)) {
            return $base;
        }
        return array_map('intval', array_merge($base, array_intersect_key($stats, $base)));
    }

    /**
     * Recalcula os totais a partir de TODOS os metas (inclusive anexos na lixeira e
     * de mimes fora dos formatos atuais). O delta incremental não tem trava e duas
     * gravações simultâneas (upload + lote) podem perder uma atualização; a aba
     * corrige isso a cada contagem.
     */
    private function recompute_stats() {
        global $wpdb;
        $stats = ['sources' => 0, 'sidecars' => 0, 'before' => 0, 'after' => 0];
        $last  = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- varredura paginada (por meta_id) dos metas do plugin para recalcular os totais; cache não se aplica.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id ASC LIMIT %d",
                self::META, $last, self::SCAN_CHUNK
            ));
            if (!$rows) {
                break;
            }
            foreach ($rows as $row) {
                $last = (int) $row->meta_id;
                $totals = self::meta_totals($this->normalize_meta(maybe_unserialize($row->meta_value)));
                foreach ($stats as $key => $value) {
                    $stats[$key] = $value + $totals[$key];
                }
            }
        } while (count($rows) === self::SCAN_CHUNK);
        update_option(self::STATS_OPTION, $stats, false);
        return $stats;
    }

    private function apply_stats_delta($old_meta, $new_meta) {
        $a = self::meta_totals($old_meta);
        $b = self::meta_totals($new_meta);
        if ($a === $b) {
            return;
        }
        $stats = self::get_stats();
        foreach ($stats as $key => $value) {
            $stats[$key] = max(0, $value - $a[$key] + $b[$key]);
        }
        update_option(self::STATS_OPTION, $stats, false);
    }

    private function log_entry($attachment_id, $file, $format, $before, $after, $status, $msg) {
        $this->log_queue[] = [
            't'      => time(),
            'id'     => (int) $attachment_id,
            'file'   => (string) $file,
            'format' => (string) $format,
            'before' => (int) $before,
            'after'  => (int) $after,
            'status' => (string) $status,
            'msg'    => (string) $msg,
        ];
    }

    /**
     * Grava a fila do request no ring buffer (uma escrita por anexo/lote, não por
     * arquivo). Autoload "no": o log só é lido na aba Imagens.
     */
    private function flush_log() {
        if (!$this->log_queue) {
            return [];
        }
        $log = get_option(self::LOG_OPTION, []);
        if (!is_array($log)) {
            $log = [];
        }
        $log = array_merge($log, $this->log_queue);
        if (count($log) > self::LOG_MAX) {
            $log = array_slice($log, -self::LOG_MAX);
        }
        update_option(self::LOG_OPTION, array_values($log), false);

        $flushed = $this->log_queue;
        $this->log_queue = [];
        return $flushed;
    }

    /** Formato de data do log do lote (template e JS). */
    public static function log_date_format() {
        /* translators: short date and time format, see https://www.php.net/manual/datetime.format.php */
        return __('M j, H:i', 'unclutter-admin');
    }

    /** Entradas para o JS com a data já formatada no fuso do site (igual às linhas do PHP). */
    private static function log_for_js(array $entries) {
        $format = self::log_date_format();
        foreach ($entries as $i => $entry) {
            $entries[$i]['when'] = wp_date($format, (int) ($entry['t'] ?? 0));
        }
        return $entries;
    }

    public static function get_log($limit = 50) {
        $log = get_option(self::LOG_OPTION, []);
        if (!is_array($log)) {
            return [];
        }
        return array_reverse(array_slice($log, -$limit)); // mais recente primeiro
    }

    // ============================================================
    // Exclusões e arquivos
    // ============================================================

    /** '' = não excluído; senão o motivo legível (vai pro log). */
    private function get_exclusion_reason($attachment_id, array $names) {
        if ($attachment_id && get_post_meta($attachment_id, self::META_EXCLUDE, true)) {
            return __('Marked as "Do not optimize this image".', 'unclutter-admin');
        }
        foreach ($names as $name) {
            $pattern = self::match_exclusion($name, $this->options['exclude_patterns']);
            if ($pattern !== false) {
                /* translators: %s: exclusion pattern that matched the file name */
                return sprintf(__('Excluded by the pattern "%s".', 'unclutter-admin'), $pattern);
            }
        }
        return '';
    }

    /**
     * Já existe um ANEXO com o nome do destino? (ex.: "foto.jpg.webp" enviado pela
     * biblioteca, ou o original_image dele, cujo anexo principal é "-scaled").
     * Arquivo com nome de sidecar que não é anexo é tratado como sidecar (nosso de
     * uma execução interrompida, ou de outro otimizador com a mesma convenção).
     */
    private function is_foreign_file($target_rel) {
        global $wpdb;
        $candidates = [$target_rel];
        foreach (['scaled', 'rotated'] as $suffix) {
            $candidates[] = preg_replace('/(\.[^.\/]+)$/', '-' . $suffix . '$1', $target_rel);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- busca pontual de anexo por _wp_attached_file (sem função do WP para isso); resultado depende do arquivo da vez.
        $found = $wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN (%s, %s, %s) LIMIT 1",
            $candidates[0], $candidates[1], $candidates[2]
        ));
        return !empty($found);
    }

    private function get_upload_dir() {
        if ($this->upload_dir === null) {
            $dir = wp_get_upload_dir();
            $this->upload_dir = (!empty($dir['basedir']) && empty($dir['error']))
                ? ['basedir' => untrailingslashit($dir['basedir']), 'baseurl' => untrailingslashit($dir['baseurl'])]
                : false;
        }
        return $this->upload_dir;
    }

    // ============================================================
    // Funções puras (sem WP) — cobertas pelo harness de teste
    // ============================================================

    /** Caminho relativo ao uploads, com "/" e sem barra inicial; '' se absoluto ou com "..". */
    public static function normalize_rel($path) {
        $path = str_replace('\\', '/', (string) $path);
        if ($path === '' || $path[0] === '/' || preg_match('#^[a-z]:/#i', $path)) {
            return '';
        }
        return self::is_safe_rel($path) ? $path : '';
    }

    public static function is_safe_rel($rel) {
        $rel = (string) $rel;
        return $rel !== '' && strpos('/' . $rel . '/', '/../') === false && strpos($rel, "\0") === false;
    }

    /** "2026/11/foto.jpg" → "2026/11/"; "foto.jpg" → "". */
    public static function rel_dirname($rel) {
        $pos = strrpos($rel, '/');
        return $pos === false ? '' : substr($rel, 0, $pos + 1);
    }

    /** O caminho é exatamente "<original>.webp" ou "<original>.avif"? */
    public static function is_sidecar_path($path, $source) {
        $path   = str_replace('\\', '/', (string) $path);
        $source = str_replace('\\', '/', (string) $source);
        foreach (array_keys(self::FORMAT_MIMES) as $format) {
            if ($path === $source . '.' . $format) {
                return true;
            }
        }
        return false;
    }

    public static function mime_from_path($path) {
        $ext = strtolower(pathinfo((string) $path, PATHINFO_EXTENSION));
        $map = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'jpe' => 'image/jpeg',
            'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif',
        ];
        return isset($map[$ext]) ? $map[$ext] : '';
    }

    private static function same_formats(array $a, array $b) {
        sort($a);
        sort($b);
        return $a === $b;
    }

    /**
     * Exclusão por nome: uma regra por linha, "*" casa qualquer sequência, sem
     * diferenciar maiúsculas. Compara só com o NOME do arquivo (sem pasta).
     * Retorna a regra que casou ou false.
     */
    public static function match_exclusion($filename, $patterns) {
        $name = (string) $filename;
        $slash = strrpos($name, '/');
        if ($slash !== false) {
            $name = substr($name, $slash + 1);
        }
        if ($name === '' || trim((string) $patterns) === '') {
            return false;
        }
        foreach (preg_split('/\r\n|\r|\n/', (string) $patterns) as $line) {
            $rule = trim($line);
            if ($rule === '') {
                continue;
            }
            $regex = '/^' . str_replace('\*', '.*', preg_quote($rule, '/')) . '$/i';
            // 'u' só quando os dois lados são UTF-8 válido (preg com 'u' falha em bytes inválidos).
            if (preg_match('//u', $rule) && preg_match('//u', $name)) {
                $regex .= 'u';
            }
            if (preg_match($regex, $name) === 1) {
                return $rule;
            }
        }
        return false;
    }

    /**
     * Conta quadros de um GIF percorrendo a estrutura de blocos (cabeçalho, tabela de
     * cores, extensões, descritores de imagem) em PHP puro. $stop_at > 0 para de
     * contar ao atingir esse número. Retorna -1 se não for GIF.
     */
    public static function gif_frame_count($data, $stop_at = 0) {
        $info = self::gif_info($data, $stop_at);
        return $info ? $info['frames'] : -1;
    }

    public static function gif_info($data, $stop_at = 0) {
        $data = (string) $data;
        $len  = strlen($data);
        if ($len < 13 || (strncmp($data, 'GIF87a', 6) !== 0 && strncmp($data, 'GIF89a', 6) !== 0)) {
            return null;
        }
        $size  = unpack('vw/vh', substr($data, 6, 4));
        $flags = ord($data[10]);
        $pos   = 13;
        if ($flags & 0x80) {
            $pos += 3 * (1 << (($flags & 0x07) + 1)); // tabela de cores global
        }

        $frames = 0;
        while ($pos < $len) {
            $byte = ord($data[$pos]);
            if ($byte === 0x3B) { // trailer
                break;
            }
            if ($byte === 0x21) { // extensão: introdutor + rótulo + sub-blocos
                $pos = self::gif_skip_sub_blocks($data, $pos + 2, $len);
            } elseif ($byte === 0x2C) { // descritor de imagem = 1 quadro
                if ($pos + 10 > $len) {
                    break;
                }
                $frames++;
                if ($stop_at > 0 && $frames >= $stop_at) {
                    break;
                }
                $iflags = ord($data[$pos + 9]);
                $pos += 10;
                if ($iflags & 0x80) {
                    $pos += 3 * (1 << (($iflags & 0x07) + 1)); // tabela de cores local
                }
                $pos = self::gif_skip_sub_blocks($data, $pos + 1, $len); // +1 = LZW min code size
            } else {
                break; // estrutura inesperada: fica com o que já contou
            }
            if ($pos < 0) {
                break; // arquivo truncado
            }
        }

        return ['frames' => $frames, 'width' => (int) $size['w'], 'height' => (int) $size['h']];
    }

    private static function gif_skip_sub_blocks($data, $pos, $len) {
        while ($pos < $len) {
            $block = ord($data[$pos]);
            $pos++;
            if ($block === 0) {
                return $pos;
            }
            $pos += $block;
        }
        return -1;
    }

    /** GIF com mais de um quadro? Arquivos > 64 MB são tratados como animados (não lemos tudo). */
    public static function is_animated_gif_file($path) {
        $size = @filesize($path);
        if ($size === false) {
            return false;
        }
        if ($size > 64 * 1024 * 1024) {
            return true;
        }
        return self::gif_frame_count(@file_get_contents($path), 2) > 1;
    }

    /**
     * Remove metadados de um JPEG SEM recomprimir: percorre os segmentos até o SOS e
     * descarta APP1 (Exif e XMP), APP13 (IPTC/Photoshop) e COM. Mantém APP0 (JFIF),
     * APP2 (perfil ICC — sem ele as cores mudam), APP14 (Adobe, necessário em CMYK)
     * e todo o resto. Do SOS em diante (dados da imagem + o que vier depois do EOI)
     * é copiado byte a byte.
     *
     * Retorno: data (string|null — null = nada a mudar ou recusado), removed (bytes),
     * orientation (EXIF), error ('' se ok).
     * Orientation ≠ 1 → recusa: sem a tag, o navegador mostraria a foto girada.
     */
    public static function strip_jpeg_metadata($data) {
        $data   = (string) $data;
        $len    = strlen($data);
        $result = ['data' => null, 'removed' => 0, 'orientation' => 1, 'error' => ''];

        if ($len < 4 || strncmp($data, "\xFF\xD8", 2) !== 0) {
            $result['error'] = 'not_jpeg';
            return $result;
        }

        $out = "\xFF\xD8";
        $pos = 2;
        $removed = 0;
        $found_sos = false;

        while ($pos < $len) {
            if (ord($data[$pos]) !== 0xFF) {
                $result['error'] = 'bad_structure';
                return $result;
            }
            $marker_start = $pos;
            while ($pos < $len && ord($data[$pos]) === 0xFF) {
                $pos++; // bytes de preenchimento
            }
            if ($pos >= $len) {
                $result['error'] = 'truncated';
                return $result;
            }
            $marker = ord($data[$pos]);
            $pos++;

            if ($marker === 0xDA || $marker === 0xD9) { // SOS ou EOI: resto copiado como está
                $out .= substr($data, $marker_start);
                $found_sos = ($marker === 0xDA);
                break;
            }
            if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) { // sem campo de tamanho
                $out .= "\xFF" . chr($marker);
                continue;
            }
            if ($marker === 0x00 || $pos + 2 > $len) {
                $result['error'] = 'bad_structure';
                return $result;
            }

            $seg_len = (ord($data[$pos]) << 8) | ord($data[$pos + 1]);
            if ($seg_len < 2 || $pos + $seg_len > $len) {
                $result['error'] = 'truncated';
                return $result;
            }

            $drop = false;
            if ($marker === 0xE1) {
                if (substr($data, $pos + 2, 6) === "Exif\0\0") {
                    $orientation = self::exif_orientation(substr($data, $pos + 8, $seg_len - 8));
                    if ($orientation > 0) {
                        $result['orientation'] = $orientation;
                    }
                }
                $drop = true;
            } elseif ($marker === 0xED || $marker === 0xFE) {
                $drop = true;
            }

            if ($drop) {
                $removed += 2 + $seg_len;
            } else {
                $out .= "\xFF" . chr($marker) . substr($data, $pos, $seg_len);
            }
            $pos += $seg_len;
        }

        if (!$found_sos) {
            $result['error'] = 'no_image_data';
            return $result;
        }
        if ($result['orientation'] !== 1) {
            return $result; // recusado; data = null
        }
        if ($removed > 0) {
            $result['data'] = $out;
            $result['removed'] = $removed;
        }
        return $result;
    }

    /** Tag Orientation (0x0112) do IFD0 de um bloco TIFF/EXIF; 0 se ausente/ilegível. */
    public static function exif_orientation($tiff) {
        $len = strlen($tiff);
        if ($len < 8) {
            return 0;
        }
        $order = substr($tiff, 0, 2);
        if ($order === 'II') {
            $u16 = 'v';
            $u32 = 'V';
        } elseif ($order === 'MM') {
            $u16 = 'n';
            $u32 = 'N';
        } else {
            return 0;
        }
        $ifd = unpack($u32, substr($tiff, 4, 4))[1];
        if ($ifd < 8 || $ifd + 2 > $len) {
            return 0;
        }
        $count = unpack($u16, substr($tiff, $ifd, 2))[1];
        for ($i = 0; $i < $count; $i++) {
            $entry = $ifd + 2 + $i * 12;
            if ($entry + 12 > $len) {
                break;
            }
            if (unpack($u16, substr($tiff, $entry, 2))[1] === 0x0112) {
                $value = unpack($u16, substr($tiff, $entry + 8, 2))[1];
                return ($value >= 1 && $value <= 8) ? $value : 0;
            }
        }
        return 0;
    }

    /** Aplica strip_jpeg_metadata num arquivo, com gravação atômica (temp + rename). */
    private function strip_exif_file($path) {
        $data = @file_get_contents($path);
        if ($data === false) {
            return ['status' => 'error', 'msg' => __('EXIF: could not read the file.', 'unclutter-admin')];
        }
        $r = self::strip_jpeg_metadata($data);
        if ($r['orientation'] !== 1) {
            /* translators: %d: value of the photo's EXIF Orientation tag */
            return ['status' => 'skipped', 'msg' => sprintf(__('EXIF kept: orientation %d (without the tag the photo would appear rotated).', 'unclutter-admin'), $r['orientation'])];
        }
        if ($r['error'] !== '') {
            /* translators: %s: technical code of the problem found in the JPEG structure */
            return ['status' => 'error', 'msg' => sprintf(__('EXIF: unrecognized JPEG structure (%s). File untouched.', 'unclutter-admin'), $r['error'])];
        }
        if ($r['data'] === null) {
            return ['status' => 'none', 'msg' => ''];
        }

        $tmp = $path . '.wpat-tmp';
        if (@file_put_contents($tmp, $r['data'], LOCK_EX) !== strlen($r['data'])) {
            wp_delete_file($tmp);
            return ['status' => 'error', 'msg' => __('EXIF: could not write the temporary file.', 'unclutter-admin')];
        }
        $perms = @fileperms($path);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- troca atômica do arquivo temporário pelo original (mesmo diretório); WP_Filesystem não oferece rename atômico.
        if (!@rename($tmp, $path)) {
            wp_delete_file($tmp);
            return ['status' => 'error', 'msg' => __('EXIF: could not replace the file.', 'unclutter-admin')];
        }
        if ($perms) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- restaura as permissões do original após a troca atômica do arquivo temporário; WP_Filesystem não se aplica ao pipeline de imagens (escrita local direta).
            @chmod($path, $perms & 0777);
        }
        return ['status' => 'exif', 'msg' => '', 'before' => strlen($data), 'after' => strlen($r['data'])];
    }

    // ============================================================
    // Entrega — <picture>
    // ============================================================

    /** Só no frontend "de verdade": fora de admin, AJAX, REST, XML-RPC, feeds e AMP. */
    private function should_deliver() {
        if (is_admin() || wp_doing_ajax()) {
            return false;
        }
        if ((defined('REST_REQUEST') && REST_REQUEST) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) {
            return false;
        }
        if (function_exists('wp_is_json_request') && wp_is_json_request()) {
            return false;
        }
        // Tags condicionais só valem depois da query (antes disso geram _doing_it_wrong).
        if (did_action('wp')) {
            if (is_feed()) {
                return false;
            }
            if ((function_exists('amp_is_request') && amp_is_request())
                || (function_exists('is_amp_endpoint') && is_amp_endpoint())) {
                return false;
            }
        }
        return true;
    }

    /** wp_content_img_tag (WP 6.0+): imagens do conteúdo, com o ID do anexo. */
    public function filter_content_img_tag($filtered_image, $context = '', $attachment_id = 0) {
        if (!is_string($filtered_image) || !$this->should_deliver()) {
            return $filtered_image;
        }
        // Já embrulhada neste request: veio do wp_get_attachment_image (ex.: galeria
        // via shortcode) ou é o passe 'template' do tema de blocos reprocessando o
        // HTML que o the_content já entregou.
        $hash = md5($filtered_image);
        if (isset($this->wrapped_registry[$hash])
            && ($this->wrapped_registry[$hash] === 'image' || $context === 'template')) {
            return $filtered_image;
        }
        $out = $this->wrap_img($filtered_image, (int) $attachment_id);
        if ($out !== $filtered_image && !isset($this->wrapped_registry[$hash])) {
            $this->wrapped_registry[$hash] = 'content';
        }
        return $out;
    }

    /** wp_get_attachment_image: imagens dos templates (destacada, logo, galerias). */
    public function filter_attachment_image($html, $attachment_id = 0, $size = '', $icon = false, $attr = []) {
        if ($icon || !is_string($html) || !$this->should_deliver()) {
            return $html;
        }
        $out = $this->wrap_img($html, (int) $attachment_id);
        if ($out !== $html) {
            $this->wrapped_registry[md5($html)] = 'image';
        }
        return $out;
    }

    /**
     * Resolve sidecars de UMA tag <img> e devolve o <picture> (ou a tag intacta).
     * Com ID: só o que está no meta (sem file_exists por imagem). Anexo com ID mas
     * sem meta = não otimizado → nada. Sem ID (img colada à mão apontando pro
     * uploads): cai no file_exists.
     */
    private function wrap_img($img, $attachment_id) {
        if (stripos($img, '<picture') !== false) {
            return $img;
        }
        $formats = $this->get_delivery_formats();
        $uploads = $this->get_upload_dir();
        if (!$formats || !$uploads) {
            return $img;
        }

        $meta = null;
        if ($attachment_id > 0) {
            $meta = $this->get_meta($attachment_id);
            if (!$meta || $meta['status'] === 'excluded') {
                return $img;
            }
        }

        $baseurl = $uploads['baseurl'];
        $basedir = $uploads['basedir'];
        $resolver = function ($url, $format) use ($meta, $baseurl, $basedir) {
            $rel = self::url_to_upload_rel($url, $baseurl);
            if ($rel === null) {
                return null;
            }
            if ($meta) {
                $entry = isset($meta['files'][$rel]) ? $meta['files'][$rel] : (isset($meta['files'][rawurldecode($rel)]) ? $meta['files'][rawurldecode($rel)] : null);
                if (!$entry || (int) ($entry[$format] ?? 0) <= 0) {
                    return null;
                }
            } else {
                // Sem id do anexo (ex.: imagem destacada em tema de blocos passando de
                // novo pelo filtro de conteúdo, ou <img> colada à mão) só dá para olhar
                // o disco. Exige tamanho > 0: um sidecar vazio deixado por outra
                // ferramenta viraria imagem quebrada no navegador.
                $candidate = $basedir . '/' . rawurldecode($rel) . '.' . $format;
                if (!is_file($candidate) || (int) @filesize($candidate) <= 0) {
                    return null;
                }
            }
            return self::sidecar_url($url, $format);
        };

        return self::rewrite_img_tag($img, $resolver, $formats);
    }

    /**
     * URL → caminho relativo ao uploads (sem query/fragmento) ou null se não é do
     * uploads. Ignora o esquema (http/https/protocol-relative) e aceita URL relativa
     * à raiz ("/wp-content/uploads/...").
     */
    public static function url_to_upload_rel($url, $baseurl) {
        $url = (string) $url;
        $path = substr($url, 0, strcspn($url, '?#'));
        if ($path === '') {
            return null;
        }
        $strip = function ($u) {
            return preg_replace('#^(?:https?:)?//#i', '', $u);
        };

        if ($path[0] === '/' && (strlen($path) < 2 || $path[1] !== '/')) {
            $base = (string) wp_parse_url($baseurl, PHP_URL_PATH);
            $base = rtrim($base, '/') . '/';
            $candidate = $path;
        } else {
            $base = rtrim($strip($baseurl), '/') . '/';
            $candidate = $strip($path);
        }

        if ($base === '/' || strncasecmp($candidate, $base, strlen($base)) !== 0) {
            return null;
        }
        $rel = substr($candidate, strlen($base));
        // Valida também a forma decodificada: o resolver usa rawurldecode($rel) para
        // olhar o disco, e "%2e%2e/" passaria pela checagem da forma crua.
        return (self::is_safe_rel($rel) && self::is_safe_rel(rawurldecode($rel))) ? $rel : null;
    }

    /** "…/foto.jpg?ver=2" → "…/foto.jpg.webp?ver=2" (mantém host, esquema e query da URL original). */
    public static function sidecar_url($url, $format) {
        $cut = strcspn($url, '?#');
        return substr($url, 0, $cut) . '.' . $format . substr($url, $cut);
    }

    /**
     * Monta o <picture> para uma tag <img> isolada.
     *
     * - <source> na ordem de $formats (AVIF antes de WebP); sem srcset, só se o src
     *   da <img> tem sidecar;
     * - srcset do <source> com TODOS os candidatos da <img>: sidecar do formato quando
     *   existe, senão o do formato seguinte (AVIF → WebP), senão a URL original (o
     *   navegador decodifica pelo conteúdo) — nunca uma versão menor esticada nem JPG
     *   onde havia WebP; o formato só é pulado se nenhum candidato tem sidecar dele;
     * - sizes copiado quando o srcset usa descritor "w";
     * - a <img> original fica EXATAMENTE como veio (loading, decoding, fetchpriority,
     *   class, style, width/height...).
     *
     * $resolver($url, $format) devolve a URL do sidecar ou null.
     */
    public static function rewrite_img_tag($img, $resolver, array $formats) {
        if (!is_string($img) || !preg_match('/^\s*<img\b[^>]*>\s*$/is', $img)) {
            return $img;
        }
        $attrs = self::parse_tag_attributes($img);
        $src = isset($attrs['src']) ? trim($attrs['src']) : '';
        if ($src === '' || stripos($src, 'data:') === 0) {
            return $img;
        }
        // Lazy loaders de terceiros (data-src...): um <source srcset> carregaria a
        // imagem na hora e anularia o lazy deles.
        foreach (['data-src', 'data-srcset', 'data-lazy-src', 'data-lazy-srcset'] as $lazy_attr) {
            if (isset($attrs[$lazy_attr])) {
                return $img;
            }
        }

        $candidates = [];
        $has_w = false;
        if (isset($attrs['srcset']) && trim($attrs['srcset']) !== '') {
            $candidates = self::parse_srcset($attrs['srcset']);
            if ($candidates === null) {
                return $img; // srcset que não sabemos ler com segurança
            }
            foreach ($candidates as $c) {
                if (substr($c['desc'], -1) === 'w') {
                    $has_w = true;
                }
            }
        }

        $sources = '';
        $formats = array_values(array_filter($formats, function ($f) { return isset(self::FORMAT_MIMES[$f]); }));
        foreach ($formats as $index => $format) {
            // Cadeia de reserva por candidato: este formato → os formatos seguintes
            // (AVIF → WebP) → original. Todo navegador com AVIF também lê WebP e
            // JPG/PNG; o type do <source> só decide se a fonte é considerada.
            $chain = array_slice($formats, $index);
            if ($candidates) {
                $parts       = [];
                $has_sidecar = false;
                foreach ($candidates as $c) {
                    $sidecar = call_user_func($resolver, $c['url'], $format);
                    if ($sidecar) {
                        $has_sidecar = true;
                    } else {
                        foreach (array_slice($chain, 1) as $fallback_format) {
                            $sidecar = call_user_func($resolver, $c['url'], $fallback_format);
                            if ($sidecar) {
                                break;
                            }
                        }
                    }
                    // Candidato sem versão neste formato entra com a próxima da cadeia
                    // (ex.: WebP dentro do <source> AVIF) ou com a URL ORIGINAL. O
                    // type do <source> só decide se o navegador considera a fonte; cada
                    // arquivo é decodificado pelo conteúdo, e todo navegador com
                    // WebP/AVIF lê JPG/PNG. Assim o srcset continua completo: nunca uma
                    // imagem menor esticada, e os outros tamanhos seguem otimizados.
                    $url = $sidecar ? $sidecar : $c['url'];
                    $parts[] = esc_url($url) . ($c['desc'] !== '' ? ' ' . $c['desc'] : '');
                }
                if (!$has_sidecar) {
                    continue;
                }
                $srcset = implode(', ', $parts);
                $sizes  = ($has_w && isset($attrs['sizes']) && $attrs['sizes'] !== '') ? $attrs['sizes'] : '';
            } else {
                // Sem srcset o navegador só tem o src: aí sim ele precisa da versão.
                $main = call_user_func($resolver, $src, $format);
                if (!$main) {
                    continue;
                }
                $srcset = esc_url($main);
                $sizes  = '';
            }

            $sources .= '<source type="' . esc_attr(self::FORMAT_MIMES[$format]) . '" srcset="' . esc_attr($srcset) . '"'
                . ($sizes !== '' ? ' sizes="' . esc_attr($sizes) . '"' : '')
                . '>';
        }

        if ($sources === '') {
            return $img;
        }
        return '<picture class="wpat-picture">' . $sources . trim($img) . '</picture>';
    }

    /** Atributos de uma tag (nome em minúsculas => valor decodificado). Primeira ocorrência vale. */
    public static function parse_tag_attributes($tag) {
        $attrs = [];
        if (!preg_match('/^\s*<[a-z0-9]+(.*?)\/?>\s*$/is', $tag, $m)) {
            return $attrs;
        }
        preg_match_all('/([^\s=\/>"\']+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/s', $m[1], $found, PREG_SET_ORDER);
        foreach ($found as $a) {
            $name = strtolower($a[1]);
            if (isset($attrs[$name])) {
                continue;
            }
            $value = '';
            if (isset($a[2]) && $a[2] !== '') {
                $value = $a[2];
            } elseif (isset($a[3]) && $a[3] !== '') {
                $value = $a[3];
            } elseif (isset($a[4])) {
                $value = $a[4];
            }
            $attrs[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return $attrs;
    }

    /**
     * "url 300w, url 1024w" → [[url, desc]]. Segue o algoritmo do HTML: a URL vai até
     * o próximo espaço (pode conter vírgula); o descritor vai até a próxima vírgula.
     * Espaço = os 5 do HTML (sem ctype_space: a extensão ctype nem sempre existe).
     * null se algum descritor não for "Nw"/"Nx" — srcset que não sabemos ler com
     * segurança fica sem <picture>.
     */
    public static function parse_srcset($srcset) {
        $s   = (string) $srcset;
        $len = strlen($s);
        $pos = 0;
        $out = [];
        while (true) {
            while ($pos < $len && (strpos(" \t\n\r\f", $s[$pos]) !== false || $s[$pos] === ',')) {
                $pos++;
            }
            if ($pos >= $len) {
                break;
            }
            $start = $pos;
            while ($pos < $len && strpos(" \t\n\r\f", $s[$pos]) === false) {
                $pos++;
            }
            $url  = substr($s, $start, $pos - $start);
            $desc = '';
            if (substr($url, -1) === ',') {
                $url = rtrim($url, ','); // "a.jpg," = candidato sem descritor
            } else {
                $desc_start = $pos;
                while ($pos < $len && $s[$pos] !== ',') {
                    $pos++;
                }
                $desc = trim(substr($s, $desc_start, $pos - $desc_start));
            }
            if ($url === '' || ($desc !== '' && !preg_match('/^\d+(?:\.\d+)?[wx]$/', $desc))) {
                return null;
            }
            $out[] = ['url' => $url, 'desc' => $desc];
        }
        return $out;
    }

    /**
     * the_content & cia. (p13, depois do wp_filter_content_tags na 12): um <picture>
     * nosso que caiu DENTRO de outro <picture> (do autor ou de outro plugin — o
     * filtro por <img> não enxerga o HTML em volta) é desfeito: volta a <img> pura.
     */
    public function unwrap_nested_pictures($content) {
        if (!is_string($content) || strpos($content, 'wpat-picture') === false || substr_count(strtolower($content), '<picture') < 2) {
            return $content;
        }
        $unwrapped = [];
        $content = self::unwrap_nested_pictures_html($content, $unwrapped);
        foreach ($unwrapped as $img) {
            // O passe 'template' do tema de blocos não deve embrulhar de novo.
            $this->wrapped_registry[md5($img)] = isset($this->wrapped_registry[md5($img)]) ? $this->wrapped_registry[md5($img)] : 'content';
        }
        return $content;
    }

    public static function unwrap_nested_pictures_html($html, array &$unwrapped = []) {
        if (!preg_match_all('#<picture\b[^>]*>|</picture\s*>#i', $html, $m, PREG_OFFSET_CAPTURE)) {
            return $html;
        }
        $stack = [];
        $cuts = []; // [início, fim) a remover
        foreach ($m[0] as $match) {
            list($tag, $offset) = $match;
            if ($tag[1] === '/') {
                $open = array_pop($stack);
                if ($open && $open['ours'] && $open['nested']) {
                    // Remove "<picture class=wpat-picture><source…>" até a <img> e o "</picture>".
                    $img_pos = stripos($html, '<img', $open['end']);
                    if ($img_pos !== false && $img_pos < $offset) {
                        $cuts[] = [$open['start'], $img_pos];
                        $cuts[] = [$offset, $offset + strlen($tag)];
                        $unwrapped[] = substr($html, $img_pos, $offset - $img_pos);
                    }
                }
                continue;
            }
            $stack[] = [
                'start'  => $offset,
                'end'    => $offset + strlen($tag),
                'ours'   => (bool) preg_match('/\bclass\s*=\s*["\']wpat-picture["\']/i', $tag),
                'nested' => count($stack) > 0,
            ];
        }
        if (!$cuts) {
            return $html;
        }
        // Dois <picture> nossos aninhados geram intervalos sobrepostos: junta antes
        // de recortar, e monta a saída numa passada só.
        usort($cuts, function ($a, $b) {
            return $a[0] - $b[0];
        });
        $merged = [];
        foreach ($cuts as $cut) {
            $last = count($merged) - 1;
            if ($last >= 0 && $cut[0] <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $cut[1]);
            } else {
                $merged[] = $cut;
            }
        }
        $out = '';
        $pos = 0;
        foreach ($merged as $cut) {
            $out .= substr($html, $pos, $cut[0] - $pos);
            $pos = $cut[1];
        }
        return $out . substr($html, $pos);
    }

    // ============================================================
    // Biblioteca de mídia
    // ============================================================

    private function current_user_can_manage() {
        return current_user_can('manage_options')
            && class_exists('WPAT_Core') && WPAT_Core::user_can_access_plugin();
    }

    private function is_eligible_attachment($post) {
        return $post && $post->post_type === 'attachment'
            && in_array($post->post_mime_type, self::SOURCE_MIMES, true);
    }

    /** Checkbox "Não otimizar esta imagem" (modal de mídia e tela de edição do anexo). */
    public function attachment_fields_to_edit($form_fields, $post) {
        if (!$this->is_eligible_attachment($post) || !$this->current_user_can_manage()) {
            return $form_fields;
        }
        $id      = (int) $post->ID;
        $checked = (bool) get_post_meta($id, self::META_EXCLUDE, true);
        $base    = 'attachments[' . $id . ']';

        // O campo oculto "_present" marca que o formulário trouxe o checkbox: sem ele,
        // um save de anexo vindo de outro lugar (sem o campo) desmarcaria a exclusão.
        $form_fields['wpat_img_exclude'] = [
            'label' => __('Optimization', 'unclutter-admin'),
            'input' => 'html',
            'html'  => '<input type="hidden" name="' . esc_attr($base . '[wpat_img_exclude_present]') . '" value="1">'
                . '<label><input type="checkbox" name="' . esc_attr($base . '[wpat_img_exclude]') . '" value="1"' . checked($checked, true, false) . '> '
                . esc_html__('Do not optimize this image', 'unclutter-admin') . '</label>',
            'helps' => __('No WebP/AVIF versions for this file (existing ones are deleted).', 'unclutter-admin'),
        ];
        return $form_fields;
    }

    public function attachment_fields_to_save($post, $attachment) {
        if (empty($attachment['wpat_img_exclude_present']) || empty($post['ID']) || !$this->current_user_can_manage()) {
            return $post;
        }
        $id = (int) $post['ID'];
        try {
            $exclude = !empty($attachment['wpat_img_exclude']);
            $was     = (bool) get_post_meta($id, self::META_EXCLUDE, true);
            if ($exclude === $was) {
                return $post;
            }
            $meta = $this->get_meta($id);
            if ($exclude) {
                update_post_meta($id, self::META_EXCLUDE, 1);
                if ($meta) {
                    $this->remove_sidecars($meta);
                }
                $this->write_meta($id, $this->build_meta('excluded', $this->get_active_formats(), [], 'excluded'));
                $file = get_post_meta($id, '_wp_attached_file', true);
                $this->log_entry($id, (string) $file, '', 0, 0, 'excluded', __('Marked as "Do not optimize this image".', 'unclutter-admin'));
                $this->flush_log();
            } else {
                delete_post_meta($id, self::META_EXCLUDE);
                // Volta a ser pendente (lote ou "Otimizar agora"); não otimiza aqui para
                // não travar o save do modal.
                if ($meta && $meta['status'] === 'excluded') {
                    $this->delete_meta($id);
                }
            }
        } catch (Throwable $e) {
            // Nunca impedir o save do anexo.
        }
        return $post;
    }

    public function add_media_column($columns) {
        if ($this->current_user_can_manage()) {
            $columns['wpat_img'] = __('Optimization', 'unclutter-admin');
        }
        return $columns;
    }

    public function render_media_column($column, $post_id) {
        if ($column === 'wpat_img') {
            // HTML montado com esc_* em column_html; wp_kses limita às tags que ele gera.
            echo wp_kses($this->column_html((int) $post_id), ['div' => ['class' => true, 'data-id' => true], 'span' => ['class' => true]]);
        }
    }

    /** Conteúdo da coluna "Otimização" (também devolvido pelo AJAX "Otimizar agora"). */
    public function column_html($attachment_id) {
        $post = get_post($attachment_id);
        $open = '<div class="wpat-img-col" data-id="' . (int) $attachment_id . '">';
        if (!$this->is_eligible_attachment($post)) {
            return $open . '—</div>';
        }
        if (get_post_meta($attachment_id, self::META_EXCLUDE, true)) {
            return $open . '<span class="wpat-img-state is-excluded">' . esc_html__('Excluded', 'unclutter-admin') . '</span></div>';
        }
        $meta = $this->get_meta($attachment_id);
        if (!$meta) {
            return $open . '<span class="wpat-img-state is-pending">' . esc_html__('Pending', 'unclutter-admin') . '</span></div>';
        }

        switch ($meta['status']) {
            case 'excluded':
                $label = __('Excluded', 'unclutter-admin');
                break;
            case 'pending':
                $label = __('Pending (incomplete)', 'unclutter-admin');
                break;
            case 'skipped':
                $reasons = [
                    'animated' => __('Skipped (animated GIF)', 'unclutter-admin'),
                    'missing'  => __('Skipped (missing file)', 'unclutter-admin'),
                ];
                $label = isset($reasons[$meta['reason']]) ? $reasons[$meta['reason']] : __('Skipped', 'unclutter-admin');
                break;
            default:
                $totals = self::meta_totals($meta);
                if ($totals['sidecars'] === 0) {
                    // 'partial' sem nenhuma versão = só erros; não mascarar como "sem ganho".
                    $label = $meta['status'] === 'partial' ? __('Failed (see log)', 'unclutter-admin') : __('No gain', 'unclutter-admin');
                    break;
                }
                $present = [];
                foreach ($meta['files'] as $entry) {
                    foreach (array_keys(self::FORMAT_MIMES) as $format) {
                        if (!empty($entry[$format]) && (int) $entry[$format] > 0) {
                            $present[$format] = ($format === 'webp') ? 'WebP' : 'AVIF';
                        }
                    }
                }
                $pct = $totals['before'] > 0 ? round(100 * ($totals['before'] - $totals['after']) / $totals['before']) : 0;
                $label = implode(' · ', $present) . ' — −' . $pct . '%';
                if ($meta['status'] === 'partial') {
                    $label .= ' ' . __('(partial)', 'unclutter-admin');
                }
        }
        return $open . '<span class="wpat-img-state is-' . esc_attr($meta['status']) . '">' . esc_html($label) . '</span></div>';
    }

    public function media_row_actions($actions, $post) {
        if ($this->is_eligible_attachment($post) && $this->current_user_can_manage()) {
            $actions['wpat_optimize'] = '<a href="#" class="wpat-img-optimize-now" data-id="' . (int) $post->ID . '">'
                . esc_html__('Optimize now', 'unclutter-admin') . '</a>';
        }
        return $actions;
    }

    /** Script inline da lista da Biblioteca (upload.php, modo lista): "Otimizar agora". */
    public function enqueue_media_library_assets($hook) {
        if ($hook !== 'upload.php' || !$this->current_user_can_manage()) {
            return;
        }
        wp_register_style('wpat-images-media', false, [], WPAT_VERSION);
        wp_enqueue_style('wpat-images-media');
        wp_add_inline_style('wpat-images-media',
            '.fixed .column-wpat_img{width:12%}'
            . '.wpat-img-state{font-size:12px}'
            . '.wpat-img-state.is-optimized{color:#007017}'
            . '.wpat-img-state.is-partial,.wpat-img-state.is-pending{color:#996800}'
            . '.wpat-img-state.is-excluded,.wpat-img-state.is-skipped{color:#646970}'
            . '.wpat-img-col.is-busy{opacity:.6}'
        );

        wp_register_script('wpat-images-media', false, ['jquery'], WPAT_VERSION, true);
        wp_enqueue_script('wpat-images-media');
        $config = [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('wpat_nonce'),
            'working' => __('Optimizing…', 'unclutter-admin'),
            'error'   => __('Optimization failed.', 'unclutter-admin'),
        ];
        wp_add_inline_script('wpat-images-media', 'window.wpatImagesMedia = ' . wp_json_encode($config, JSON_HEX_TAG) . ";\n" . <<<'JS'
(function ($) {
    'use strict';
    var cfg = window.wpatImagesMedia;
    // Anexo grande pode ficar "pending" (orçamento de tempo); repete até terminar.
    function run(id, $cell, resume, tries) {
        $.post(cfg.ajaxUrl, { action: 'wpat_images_optimize_one', nonce: cfg.nonce, id: id, resume: resume ? 1 : 0 })
            .done(function (r) {
                if (!r || !r.success) {
                    $cell.removeClass('is-busy').text((r && r.data && r.data.message) || cfg.error);
                    return;
                }
                $cell.replaceWith(r.data.html);
                if (r.data.pending && tries < 10) {
                    var $next = $('.wpat-img-col[data-id="' + id + '"]').addClass('is-busy');
                    run(id, $next, true, tries + 1);
                }
            })
            .fail(function () { $cell.removeClass('is-busy').text(cfg.error); });
    }
    $(document).on('click', '.wpat-img-optimize-now', function (e) {
        e.preventDefault();
        var id = parseInt($(this).data('id'), 10);
        var $cell = $('.wpat-img-col[data-id="' + id + '"]');
        if (!id || $cell.hasClass('is-busy')) { return; }
        $cell.addClass('is-busy').text(cfg.working);
        run(id, $cell, false, 0);
    });
})(jQuery);
JS
        );
    }

    // ============================================================
    // Contagem e seleção de candidatos (lote)
    // ============================================================

    /**
     * Classifica um anexo. 'count' = categoria nos contadores; 'needs' = o lote
     * normal deve processá-lo; 'excluded' = excluído agora (checkbox/padrão).
     * O estado vem só do meta — o lote é retomável mesmo depois de recarregar a página.
     */
    private function categorize($attached_file, $meta, $flag_excluded, array $formats) {
        // Mesmos nomes que o process_attachment usou (gravados no meta) — com listas
        // diferentes os dois discordam da exclusão e o lote pega o anexo para sempre.
        // Sem meta (nunca processado), aproxima o original_image sem ler o metadata.
        $names = ($meta && $meta['names']) ? $meta['names'] : [];
        if (!$names && $attached_file) {
            $base = wp_basename($attached_file);
            $names[] = $base;
            // "foto-scaled.jpg" → "foto.jpg".
            $alt = preg_replace('/-(?:scaled|rotated)(?=\.[^.]+$)/i', '', $base);
            if ($alt !== $base) {
                $names[] = $alt;
            }
        }
        $excluded = $flag_excluded;
        if (!$excluded) {
            foreach ($names as $name) {
                if (self::match_exclusion($name, $this->options['exclude_patterns']) !== false) {
                    $excluded = true;
                    break;
                }
            }
        }

        if ($excluded) {
            // Excluída depois de otimizada: ainda tem sidecars para apagar.
            return ['count' => 'excluded', 'needs' => $meta && $meta['status'] !== 'excluded', 'excluded' => true];
        }
        $pending = ['count' => 'pending', 'needs' => true, 'excluded' => false];
        if (!$meta || in_array($meta['status'], ['pending', 'excluded'], true) || array_diff($formats, $meta['formats'])) {
            return $pending;
        }
        // "Remover EXIF" ligado depois: JPEG já processado sem a remoção volta a pendente.
        // Vale para 'partial' também (um formato falhou, ex.: AVIF sem suporte): a remoção
        // roda antes de codificar e marca 'exif' na mesma gravação do meta, então o anexo
        // não volta ao lote depois. Fora: 'partial' de crash/exceção (repetiria a falha) e
        // 'skipped' que não seja "nada a gerar".
        if (!empty($this->options['strip_exif']) && empty($meta['exif'])
            && self::mime_from_path($attached_file) === 'image/jpeg'
            && ($meta['status'] === 'optimized'
                || ($meta['status'] === 'partial' && !in_array($meta['reason'], ['crashed', 'exception'], true))
                || ($meta['status'] === 'skipped' && $meta['reason'] === 'nothing'))) {
            return $pending;
        }
        if ($meta['status'] === 'skipped') {
            if ($meta['reason'] === 'animated' && $this->options['animated_gif'] === 'webp') {
                return $pending; // modo mudou para "gerar WebP animado"
            }
            return ['count' => 'skipped', 'needs' => false, 'excluded' => false];
        }
        return ['count' => 'optimized', 'needs' => false, 'excluded' => false];
    }

    /**
     * Varre os anexos elegíveis (por ID, a partir de $after_id) e devolve contadores
     * + até $collect candidatos. $force_since > 0: modo "Re-otimizar tudo" — também
     * são candidatos os anexos com meta mais antigo que o início da rodada.
     *
     * $count_all = false: só busca candidatos (consultas pequenas) e para assim que
     * tem $collect; 'more' diz se há outro candidato depois deles. Os contadores
     * saem parciais nesse modo.
     */
    private function scan($collect = 0, $force_since = 0, $after_id = 0, $count_all = true) {
        global $wpdb;
        $formats = $this->get_active_formats();
        $mimes   = $this->eligible_mimes($formats);
        $counts  = ['total' => 0, 'optimized' => 0, 'pending' => 0, 'excluded' => 0, 'skipped' => 0];
        $result  = ['counts' => $counts, 'remaining' => 0, 'candidates' => [], 'more' => false];
        if (!$mimes) {
            return $result;
        }

        $chunk = $count_all ? self::SCAN_CHUNK : self::CANDIDATE_CHUNK;
        $in    = implode(',', array_fill(0, count($mimes), '%s'));
        $last  = (int) $after_id;
        do {
            // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $in é só a lista de placeholders %s (array_fill) e todos os valores vão no array do prepare(); $sql já sai do prepare(); varredura paginada da biblioteca, cache não se aplica.
            $sql = $wpdb->prepare(
                "SELECT p.ID, af.meta_value AS file, om.meta_value AS opt, ex.meta_value AS excl
                 FROM {$wpdb->posts} p
                 LEFT JOIN {$wpdb->postmeta} af ON af.post_id = p.ID AND af.meta_key = '_wp_attached_file'
                 LEFT JOIN {$wpdb->postmeta} om ON om.post_id = p.ID AND om.meta_key = %s
                 LEFT JOIN {$wpdb->postmeta} ex ON ex.post_id = p.ID AND ex.meta_key = %s
                 WHERE p.post_type = 'attachment' AND p.post_status <> 'trash' AND p.ID > %d
                   AND p.post_mime_type IN ($in)
                 ORDER BY p.ID ASC LIMIT %d",
                array_merge([self::META, self::META_EXCLUDE, $last], $mimes, [$chunk])
            );
            $rows = $wpdb->get_results($sql);
            // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            if (!$rows) {
                break;
            }
            foreach ($rows as $row) {
                $id = (int) $row->ID;
                if ($id === $last) {
                    continue; // linha duplicada (meta repetido) — conta uma vez
                }
                $last = $id;
                $meta = $row->opt ? $this->normalize_meta(maybe_unserialize($row->opt)) : null;
                $cat  = $this->categorize((string) $row->file, $meta, !empty($row->excl), $formats);

                $result['counts']['total']++;
                $result['counts'][$cat['count']]++;

                $forced = $force_since > 0 && !$cat['excluded'] && (!$meta || $meta['updated'] < $force_since);
                if ($cat['needs'] || $forced) {
                    $result['remaining']++;
                    if (count($result['candidates']) < $collect) {
                        $result['candidates'][] = [
                            'id'    => $id,
                            'file'  => (string) $row->file,
                            'excl'  => !empty($row->excl),
                            'cat'   => $cat['count'],
                            'fresh' => $forced && $meta !== null,
                        ];
                    } elseif (!$count_all) {
                        $result['more'] = true;
                        break 2;
                    }
                }
            }
        } while (count($rows) === $chunk);

        return $result;
    }

    // ============================================================
    // AJAX
    // ============================================================

    private function verify_ajax() {
        if (!check_ajax_referer('wpat_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => __('Invalid nonce. Reload the page.', 'unclutter-admin')], 403);
        }
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied.', 'unclutter-admin')], 403);
        }
        if (!class_exists('WPAT_Core') || !WPAT_Core::user_can_access_plugin()) {
            wp_send_json_error(['message' => __('No access to the plugin.', 'unclutter-admin')], 403);
        }
    }

    public function ajax_scan() {
        $this->verify_ajax();
        $scan = $this->scan(0, 0);
        wp_send_json_success([
            'counts'     => $scan['counts'],
            'stats'      => $this->recompute_stats(),
            'formats'    => $this->get_active_formats(),
            'forceSince' => (int) get_option(self::FORCE_OPTION, 0),
        ]);
    }

    /**
     * Um lote. A contagem completa da biblioteca só roda na 1ª chamada de cada
     * rodada (cursor 0) e fica em transient; as seguintes buscam candidatos a partir
     * do cursor (último ID resolvido) em consultas pequenas.
     */
    public function ajax_process_batch() {
        $this->verify_ajax();

        if (!$this->get_active_formats()) {
            wp_send_json_error(['message' => __('No supported format is checked under "Formats".', 'unclutter-admin')]);
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce já verificado por verify_ajax() no início do método.
        $force  = !empty($_POST['force']);
        $since  = isset($_POST['since']) ? absint($_POST['since']) : 0;
        $cursor = isset($_POST['cursor']) ? absint($_POST['cursor']) : 0;
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $saved_since = (int) get_option(self::FORCE_OPTION, 0);
        if ($force && !$since) {
            // Início da rodada "Re-otimizar tudo". Persistido para a rodada sobreviver
            // a fechar a aba: "Otimizar pendentes" continua dela.
            $since = time();
            update_option(self::FORCE_OPTION, $since, false);
        } elseif (!$force && $saved_since > 0) {
            $force = true;
            $since = $saved_since;
        }
        $force_since = $force ? $since : 0;

        $this->raise_limits(self::BATCH_BUDGET);
        $started  = microtime(true);
        $deadline = $started + self::BATCH_BUDGET;
        $formats  = $this->get_active_formats();

        $state_key = 'wpat_images_batch_' . get_current_user_id();
        $signature = md5((string) wp_json_encode([
            $formats,
            $this->options['exclude_patterns'],
            $this->options['animated_gif'],
            !empty($this->options['strip_exif']),
            $force_since,
        ]));
        // 1ª chamada da execução (cont=0) sempre reconta; as seguintes usam o cache
        // mesmo com o cursor ainda em 0 (1º candidato pendente por tempo). Config mudou
        // no meio (assinatura diferente): reconta E volta o cursor ao começo, senão os
        // anexos abaixo dele que viraram pendentes ficariam de fora desta execução.
        $state = !empty($_POST['cont']) ? get_transient($state_key) : false; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checado no início do handler.
        if (is_array($state) && ($state['sig'] ?? '') !== $signature) {
            $cursor = 0;
        }
        if (!is_array($state) || ($state['sig'] ?? '') !== $signature || !isset($state['counts'], $state['remaining'])) {
            $full  = $this->scan(0, $force_since);
            $state = ['sig' => $signature, 'counts' => $full['counts'], 'remaining' => $full['remaining']];
        }
        $counts    = $state['counts'];
        $remaining = (int) $state['remaining'];

        $found       = $this->scan(self::BATCH_SIZE, $force_since, $cursor, false);
        $processed   = [];
        $next_cursor = $cursor;
        $blocked     = false; // um candidato continua pendente: o cursor não passa dele

        foreach ($found['candidates'] as $candidate) {
            if ($processed && microtime(true) >= $deadline) {
                break;
            }
            $id = $candidate['id'];
            $units = 0;
            try {
                $r = $this->process_attachment($id, ['fresh' => $candidate['fresh'], 'deadline' => $deadline]);
                $status = $r['status'];
                $units  = (int) $r['units'];
                $this->save_refreshed_metadata($id, $r);
            } catch (Throwable $e) {
                /* translators: %s: error message of the caught exception */
                $this->log_entry($id, $candidate['file'], '', 0, 0, 'error', sprintf(__('Unexpected failure: %s', 'unclutter-admin'), $e->getMessage()));
                $this->mark_failed($id);
                $status = 'partial';
            }
            // 'progress': anexo grande que volta 'pending' por tempo, mas codificou algo —
            // o JS não conta como repetição.
            $processed[] = ['id' => $id, 'status' => $status, 'progress' => $status === 'pending' && $units > 0];

            // Contadores atualizados sem varrer tudo de novo: reclassifica só este anexo.
            $meta  = $this->get_meta($id);
            $after = $this->categorize($candidate['file'], $meta, $candidate['excl'], $formats);
            if ($after['count'] !== $candidate['cat']) {
                $counts[$candidate['cat']] = max(0, $counts[$candidate['cat']] - 1);
                $counts[$after['count']]++;
            }
            $still = $after['needs'] || ($force_since && !$after['excluded'] && (!$meta || $meta['updated'] < $force_since));
            if ($still) {
                $blocked = true;
            } else {
                $remaining = max(0, $remaining - 1);
                if (!$blocked) {
                    $next_cursor = $id;
                }
            }
        }

        $done = !$found['more'] && !$blocked && count($processed) === count($found['candidates']);
        if ($done) {
            $remaining = 0;
            delete_transient($state_key);
            if ($force_since && (int) get_option(self::FORCE_OPTION, 0) === $force_since) {
                delete_option(self::FORCE_OPTION); // rodada forçada concluída
            }
        } else {
            // A contagem em cache pode ter ficado para trás (upload durante o lote).
            $remaining = max(1, $remaining);
            set_transient($state_key, ['sig' => $signature, 'counts' => $counts, 'remaining' => $remaining], self::BATCH_STATE_TTL);
        }

        wp_send_json_success([
            'processed' => $processed,
            'counts'    => $counts,
            'remaining' => $remaining,
            'done'      => $done,
            'since'     => $force_since,
            'cursor'    => $next_cursor,
            'stats'     => self::get_stats(),
            'log'       => self::log_for_js(array_reverse($this->flush_log())),
        ]);
    }

    public function ajax_remove_all() {
        $this->verify_ajax();
        global $wpdb;

        // Só apaga arquivos: cabe no orçamento do lote sem mexer nos limites do PHP.
        $deadline = microtime(true) + self::BATCH_BUDGET;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- próximo lote de anexos com o meta do plugin; muda a cada chamada, cache não se aplica.
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY post_id ASC LIMIT %d",
            self::META, self::REMOVE_BATCH
        ));

        $files = 0;
        $done_ids = [];
        foreach ($ids as $id) {
            if ($done_ids && microtime(true) >= $deadline) {
                break;
            }
            $id = (int) $id;
            $meta = $this->get_meta($id);
            if ($meta) {
                $files += $this->remove_sidecars($meta);
            }
            $this->delete_meta($id);
            $done_ids[] = $id;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- contagem do progresso da remoção em lotes; muda a cada chamada, cache não se aplica.
        $remaining = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s",
            self::META
        ));
        if ($remaining === 0) {
            // Fim da remoção: zera os totais (corrige qualquer desvio acumulado).
            update_option(self::STATS_OPTION, ['sources' => 0, 'sidecars' => 0, 'before' => 0, 'after' => 0], false);
            // Sem nenhuma versão no disco, uma rodada "Re-otimizar tudo" pendente não tem o que refazer.
            delete_option(self::FORCE_OPTION);
        }
        if ($files > 0) {
            /* translators: 1: number of .webp/.avif files removed, 2: number of attachments */
            $this->log_entry(0, '', '', 0, 0, 'removed', sprintf(__('%1$d optimized versions removed from %2$d attachments.', 'unclutter-admin'), $files, count($done_ids)));
        }

        wp_send_json_success([
            'processed' => array_map(function ($id) {
                return ['id' => $id, 'status' => 'removed'];
            }, $done_ids),
            'removed_files' => $files,
            'remaining'     => $remaining,
            'done'          => $remaining === 0,
            'stats'         => self::get_stats(),
            'log'           => self::log_for_js(array_reverse($this->flush_log())),
        ]);
    }

    public function ajax_optimize_one() {
        $this->verify_ajax();

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce já verificado por verify_ajax() no início do método.
        $id   = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $post = $id ? get_post($id) : null;
        if (!$this->is_eligible_attachment($post)) {
            wp_send_json_error(['message' => __('Invalid attachment or not an eligible image.', 'unclutter-admin')]);
        }
        if (!$this->get_active_formats()) {
            wp_send_json_error(['message' => __('No supported format is checked.', 'unclutter-admin')]);
        }

        $this->raise_limits(self::UPLOAD_BUDGET);
        try {
            // 1ª chamada recomeça do zero; as seguintes ("resume") continuam um anexo
            // que ficou pendente por tempo.
            $r = $this->process_attachment($id, [
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce já verificado por verify_ajax() no início do método.
                'fresh'    => empty($_POST['resume']),
                'deadline' => microtime(true) + self::UPLOAD_BUDGET,
            ]);
            $status = $r['status'];
            $this->save_refreshed_metadata($id, $r);
        } catch (Throwable $e) {
            /* translators: %s: error message of the caught exception */
            $this->log_entry($id, (string) get_post_meta($id, '_wp_attached_file', true), '', 0, 0, 'error', sprintf(__('Unexpected failure: %s', 'unclutter-admin'), $e->getMessage()));
            $this->mark_failed($id);
            $status = 'partial';
        }
        $log = $this->flush_log();

        wp_send_json_success([
            'status'  => $status,
            'pending' => $status === 'pending',
            'html'    => $this->column_html($id),
            'log'     => self::log_for_js(array_reverse($log)),
        ]);
    }

    public function ajax_clear_log() {
        $this->verify_ajax();
        delete_option(self::LOG_OPTION);
        wp_send_json_success(['message' => __('Log cleared.', 'unclutter-admin')]);
    }
}
