<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- template incluído dentro de um método (WPAT_Core::render_admin_page): as variáveis são locais, não globais.
/**
 * Template parcial: Imagens (otimização WebP/AVIF em versões paralelas)
 *
 * Configurações dentro do #wpat-form (auto-save do admin.js via wpat_save_settings,
 * module "images"). Lote e log ficam FORA do form — não têm campos de configuração
 * e são tocados só pelo assets/js/images.js.
 */

if (!defined('ABSPATH')) {
    exit;
}

$img_options    = isset($options['images']) ? $options['images'] : WPAT_Image_Optimizer::get_options();
$img_supported  = WPAT_Image_Optimizer::get_supported_formats();
$img_anim_ok    = WPAT_Image_Optimizer::imagick_supports_animated_webp();
$img_stats      = WPAT_Image_Optimizer::get_stats();
$img_log        = WPAT_Image_Optimizer::get_log(50);
$img_log_labels = WPAT_Image_Optimizer::get_log_status_labels();

$img_saved_bytes = max(0, $img_stats['before'] - $img_stats['after']);
$img_saved_pct   = $img_stats['before'] > 0 ? round(100 * $img_saved_bytes / $img_stats['before']) : 0;

$img_format_labels = [
    'webp' => ['title' => 'WebP', 'help' => __('Suportado por todos os navegadores atuais. Rápido de gerar.', 'wp-admin-toolkit')],
    'avif' => ['title' => 'AVIF', 'help' => __('Arquivos menores que WebP, mas a geração é bem mais lenta.', 'wp-admin-toolkit')],
];
?>

<div id="wpat-images-app">

<form id="wpat-form" data-module="images" class="wpat-images-form">

    <!-- Ponte de auto-save: campos range/number/textarea/select não disparam o
         auto-save do admin.js (que só escuta checkboxes). O images.js dispara
         "change" neste checkbox SEM name — o admin.js salva o form inteiro e o
         collectFormData ignora o próprio checkbox. -->
    <input type="checkbox" id="wpat-images-save-bridge" hidden aria-hidden="true" tabindex="-1">

    <!-- Seção: Formatos -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Formatos', 'wp-admin-toolkit'); ?></h4>
                <p><?php esc_html_e('Gera versões WebP e/ou AVIF ao lado de cada arquivo (ex.: foto.jpg.webp). O JPG/PNG/GIF original e as miniaturas do WordPress nunca são alterados.', 'wp-admin-toolkit'); ?></p>
            </div>
            <div class="wpat-col-right">
                <?php foreach ($img_format_labels as $fmt => $fmt_info) :
                    $fmt_supported = !empty($img_supported[$fmt]);
                    $fmt_checked   = in_array($fmt, (array) $img_options['formats'], true);
                    $quality_key   = 'quality_' . $fmt;
                    $quality_id    = 'wpat_img_quality_' . $fmt;
                ?>
                    <div class="wpat-img-format<?php echo $fmt_supported ? '' : ' is-unsupported'; ?>">
                        <div class="wpat-img-format-head">
                            <label class="wpat-checkbox">
                                <input type="checkbox"
                                       name="formats[]"
                                       value="<?php echo esc_attr($fmt); ?>"
                                       <?php checked($fmt_checked); ?>
                                       <?php disabled(!$fmt_supported); ?>>
                                <span class="wpat-checkbox-mark"></span>
                                <span class="wpat-checkbox-label"><strong><?php echo esc_html($fmt_info['title']); ?></strong></span>
                            </label>
                            <?php if ($fmt_supported) : ?>
                                <span class="wpat-img-badge is-ok"><?php esc_html_e('suportado', 'wp-admin-toolkit'); ?></span>
                            <?php else : ?>
                                <span class="wpat-img-badge is-off"><?php esc_html_e('não suportado neste servidor', 'wp-admin-toolkit'); ?></span>
                            <?php endif; ?>
                        </div>
                        <p class="wpat-img-help"><?php echo esc_html($fmt_info['help']); ?></p>
                        <div class="wpat-range-field wpat-img-quality">
                            <label class="wpat-img-quality-label" for="<?php echo esc_attr($quality_id); ?>"><?php esc_html_e('Qualidade', 'wp-admin-toolkit'); ?></label>
                            <input type="range"
                                   name="<?php echo esc_attr($quality_key); ?>"
                                   id="<?php echo esc_attr($quality_id); ?>"
                                   min="1"
                                   max="100"
                                   value="<?php echo esc_attr($img_options[$quality_key]); ?>">
                            <span class="wpat-range-value" data-range-for="<?php echo esc_attr($quality_id); ?>"><?php echo esc_html($img_options[$quality_key]); ?>%</span>
                        </div>
                    </div>
                <?php endforeach; ?>

                <div class="wpat-field-note">
                    <span class="dashicons dashicons-info"></span>
                    <span><?php esc_html_e('Se a versão gerada não ficar menor que o original, ela é descartada ("sem ganho"). Mudou a qualidade? Use "Re-otimizar tudo" para refazer as versões existentes.', 'wp-admin-toolkit'); ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Seção: No upload -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('No upload', 'wp-admin-toolkit'); ?></h4>
                <p><?php esc_html_e('Otimiza cada imagem logo depois que o WordPress gera as miniaturas (também ao regenerar miniaturas). Imagens muito grandes podem ficar pendentes para o lote.', 'wp-admin-toolkit'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox" name="enabled" value="1" <?php checked(!empty($img_options['enabled'])); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Otimizar automaticamente no upload', 'wp-admin-toolkit'); ?></span>
                </label>

                <div class="wpat-field wpat-img-field">
                    <label class="wpat-checkbox">
                        <input type="checkbox" name="optimize_thumbnails" value="1" <?php checked(!empty($img_options['optimize_thumbnails'])); ?>>
                        <span class="wpat-checkbox-mark"></span>
                        <span class="wpat-checkbox-label"><?php esc_html_e('Incluir miniaturas (todos os tamanhos gerados + original)', 'wp-admin-toolkit'); ?></span>
                    </label>
                    <p class="wpat-img-help wpat-img-indent"><?php esc_html_e('Desmarcado: só o arquivo principal recebe versões otimizadas.', 'wp-admin-toolkit'); ?></p>
                </div>

                <div class="wpat-field wpat-img-field">
                    <label class="wpat-checkbox">
                        <input type="checkbox" name="resize_enabled" id="wpat_img_resize_enabled" value="1" <?php checked(!empty($img_options['resize_enabled'])); ?>>
                        <span class="wpat-checkbox-mark"></span>
                        <span class="wpat-checkbox-label"><?php esc_html_e('Limitar o tamanho de imagens grandes', 'wp-admin-toolkit'); ?></span>
                    </label>
                    <div class="wpat-img-resize-field wpat-img-indent" <?php echo empty($img_options['resize_enabled']) ? 'hidden' : ''; ?>>
                        <label class="wpat-label" for="wpat_img_max_dimension"><?php esc_html_e('Aresta longa máxima', 'wp-admin-toolkit'); ?></label>
                        <div class="wpat-img-inline">
                            <input type="number" class="wpat-img-number" name="max_dimension" id="wpat_img_max_dimension" min="100" max="8192" step="1" value="<?php echo esc_attr($img_options['max_dimension']); ?>">
                            <span class="wpat-img-unit">px</span>
                        </div>
                    </div>
                    <p class="wpat-img-help wpat-img-indent"><?php esc_html_e('Usa o recurso nativo do WordPress: o original fica guardado e o site passa a usar uma cópia "-scaled". Desmarcado = padrão do WordPress (2560 px). Vale para novos uploads; o WordPress não reduz PNGs.', 'wp-admin-toolkit'); ?></p>
                </div>
            </div>
        </div>
    </div>

    <!-- Seção: Metadados -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Metadados', 'wp-admin-toolkit'); ?></h4>
                <p><?php esc_html_e('Fotos de celular carregam localização (GPS), modelo da câmera e outros dados que ficam públicos junto com a imagem.', 'wp-admin-toolkit'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-checkbox">
                    <input type="checkbox" name="strip_exif" value="1" <?php checked(!empty($img_options['strip_exif'])); ?>>
                    <span class="wpat-checkbox-mark"></span>
                    <span class="wpat-checkbox-label"><?php esc_html_e('Remover EXIF, XMP e IPTC dos JPEGs', 'wp-admin-toolkit'); ?></span>
                </label>
                <p class="wpat-img-help wpat-img-indent"><?php esc_html_e('Vale para novos uploads mesmo com "Otimizar automaticamente no upload" desligado. Nas imagens que já estão na biblioteca, a remoção roda pelo lote ("Otimizar pendentes"), que exige ao menos um formato marcado.', 'wp-admin-toolkit'); ?></p>
                <div class="wpat-field-note">
                    <span class="dashicons dashicons-info"></span>
                    <span><?php esc_html_e('Sem perda de qualidade: só os blocos de metadados saem, a imagem não é recomprimida (o perfil de cor é mantido). Fotos com orientação EXIF diferente de 1 são puladas — sem a tag apareceriam giradas. As versões WebP/AVIF nunca levam metadados, com ou sem esta opção.', 'wp-admin-toolkit'); ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Seção: GIF animado -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('GIF animado', 'wp-admin-toolkit'); ?></h4>
                <p><?php esc_html_e('GIFs estáticos são otimizados como qualquer imagem. Para os animados, escolha o que fazer.', 'wp-admin-toolkit'); ?></p>
            </div>
            <div class="wpat-col-right">
                <select name="animated_gif" id="wpat_img_animated_gif" class="wpat-img-select">
                    <option value="skip" <?php selected($img_options['animated_gif'], 'skip'); ?>><?php esc_html_e('Ignorar (mantém só o GIF)', 'wp-admin-toolkit'); ?></option>
                    <option value="webp" <?php selected($img_options['animated_gif'], 'webp'); ?>><?php esc_html_e('Gerar WebP animado', 'wp-admin-toolkit'); ?></option>
                </select>
                <?php if (!$img_anim_ok) : ?>
                    <span class="wpat-img-badge is-off"><?php esc_html_e('Imagick com WebP indisponível — GIFs animados serão ignorados', 'wp-admin-toolkit'); ?></span>
                <?php endif; ?>
                <p class="wpat-img-help"><?php esc_html_e('WebP animado exige a extensão Imagick e preserva o tempo de cada quadro e o loop.', 'wp-admin-toolkit'); ?></p>
            </div>
        </div>
    </div>

    <!-- Seção: Exclusões -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Exclusões', 'wp-admin-toolkit'); ?></h4>
                <p><?php esc_html_e('Imagens que não devem ganhar versões otimizadas.', 'wp-admin-toolkit'); ?></p>
            </div>
            <div class="wpat-col-right">
                <div class="wpat-field">
                    <label class="wpat-label" for="wpat_img_exclude_patterns"><?php esc_html_e('Padrões de nome de arquivo (um por linha)', 'wp-admin-toolkit'); ?></label>
                    <textarea name="exclude_patterns"
                              id="wpat_img_exclude_patterns"
                              class="wpat-img-textarea"
                              rows="4"
                              spellcheck="false"
                              placeholder="<?php echo esc_attr("logo-*\n*-nooptimize.*"); ?>"><?php echo esc_textarea($img_options['exclude_patterns']); ?></textarea>
                    <p class="wpat-img-help"><?php esc_html_e('"*" vale qualquer sequência; maiúsculas e minúsculas tanto faz. Compara só com o nome do arquivo, sem a pasta.', 'wp-admin-toolkit'); ?></p>
                </div>

                <div class="wpat-field">
                    <label class="wpat-label" for="wpat_img_exclude_min_kb"><?php esc_html_e('Ignorar arquivos menores que', 'wp-admin-toolkit'); ?></label>
                    <div class="wpat-img-inline">
                        <input type="number" class="wpat-img-number" name="exclude_min_kb" id="wpat_img_exclude_min_kb" min="0" max="102400" step="1" value="<?php echo esc_attr($img_options['exclude_min_kb']); ?>">
                        <span class="wpat-img-unit">KB</span>
                    </div>
                    <p class="wpat-img-help"><?php esc_html_e('0 = otimiza todos. Vale por arquivo (miniaturas pequenas também são puladas).', 'wp-admin-toolkit'); ?></p>
                </div>

                <div class="wpat-field-note">
                    <span class="dashicons dashicons-info"></span>
                    <span><?php esc_html_e('Para excluir uma imagem específica, marque "Não otimizar esta imagem" nos detalhes do anexo na Biblioteca de Mídia.', 'wp-admin-toolkit'); ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Seção: Entrega -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Entrega', 'wp-admin-toolkit'); ?></h4>
                <p><?php esc_html_e('Como o site serve as versões otimizadas aos visitantes.', 'wp-admin-toolkit'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox" name="delivery_picture" value="1" <?php checked(!empty($img_options['delivery_picture'])); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Servir via <picture> (AVIF → WebP → original)', 'wp-admin-toolkit'); ?></span>
                </label>
                <p class="wpat-img-help"><?php esc_html_e('O navegador escolhe o melhor formato que suporta; os antigos continuam recebendo o original. Desligar só para a entrega — os arquivos continuam no disco.', 'wp-admin-toolkit'); ?></p>

                <div class="wpat-field wpat-img-field">
                    <label class="wpat-label" for="wpat_img_lazy_eager_count"><?php esc_html_e('Imagens do topo sem lazy loading', 'wp-admin-toolkit'); ?></label>
                    <div class="wpat-img-inline">
                        <input type="number" class="wpat-img-number" name="lazy_eager_count" id="wpat_img_lazy_eager_count" min="0" max="20" step="1" placeholder="3" value="<?php echo esc_attr($img_options['lazy_eager_count']); ?>">
                        <span class="wpat-img-unit"><?php esc_html_e('imagens', 'wp-admin-toolkit'); ?></span>
                    </div>
                    <p class="wpat-img-help"><?php esc_html_e('O WordPress já aplica loading="lazy" nativamente; aqui você só ajusta quantas das primeiras imagens da página carregam sem ele. Vazio = padrão do WordPress (3).', 'wp-admin-toolkit'); ?></p>
                </div>
            </div>
        </div>
    </div>

</form>

<div class="wpat-images-tools">

    <!-- Seção: Otimização em lote -->
    <div class="wpat-section" id="wpat-img-bulk">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Otimização em lote', 'wp-admin-toolkit'); ?></h4>
                <p><?php esc_html_e('Processa a biblioteca existente em pequenos lotes. Pode fechar a página: o progresso fica salvo em cada imagem e "Otimizar pendentes" continua de onde parou (inclusive uma rodada de "Re-otimizar tudo").', 'wp-admin-toolkit'); ?></p>
            </div>
            <div class="wpat-col-right">
                <div class="wpat-img-counters">
                    <?php
                    $img_counter_labels = [
                        'total'     => __('Elegíveis', 'wp-admin-toolkit'),
                        'optimized' => __('Otimizadas', 'wp-admin-toolkit'),
                        'pending'   => __('Pendentes', 'wp-admin-toolkit'),
                        'excluded'  => __('Excluídas', 'wp-admin-toolkit'),
                        'skipped'   => __('Ignoradas', 'wp-admin-toolkit'),
                    ];
                    foreach ($img_counter_labels as $counter_key => $counter_label) : ?>
                        <div class="wpat-img-counter is-<?php echo esc_attr($counter_key); ?>">
                            <span class="wpat-img-counter-num" data-count="<?php echo esc_attr($counter_key); ?>">—</span>
                            <span class="wpat-img-counter-label"><?php echo esc_html($counter_label); ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="wpat-img-actions">
                    <button type="button" class="button wpat-img-btn-primary" data-img-action="optimize">
                        <span class="dashicons dashicons-images-alt2"></span><?php esc_html_e('Otimizar pendentes', 'wp-admin-toolkit'); ?>
                    </button>
                    <button type="button" class="button" data-img-action="force">
                        <span class="dashicons dashicons-update"></span><?php esc_html_e('Re-otimizar tudo', 'wp-admin-toolkit'); ?>
                    </button>
                    <button type="button" class="button wpat-img-btn-danger" data-img-action="remove">
                        <span class="dashicons dashicons-trash"></span><?php esc_html_e('Remover versões otimizadas', 'wp-admin-toolkit'); ?>
                    </button>
                </div>

                <div class="wpat-img-progress" hidden>
                    <div class="wpat-img-progress-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span></span></div>
                    <div class="wpat-img-progress-meta">
                        <span class="wpat-img-progress-text"></span>
                        <span class="wpat-img-progress-buttons">
                            <button type="button" class="button button-small" data-img-action="pause"><?php esc_html_e('Pausar', 'wp-admin-toolkit'); ?></button>
                            <button type="button" class="button button-small" data-img-action="cancel"><?php esc_html_e('Cancelar', 'wp-admin-toolkit'); ?></button>
                        </span>
                    </div>
                </div>
                <p class="wpat-img-status" aria-live="polite"></p>
            </div>
        </div>
    </div>

    <!-- Seção: Log -->
    <div class="wpat-section" id="wpat-img-log">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Log', 'wp-admin-toolkit'); ?></h4>
                <p><?php esc_html_e('Últimos 50 registros (o histórico guarda 300). Os totais refletem as versões otimizadas que existem agora, comparando cada arquivo com a menor versão gerada.', 'wp-admin-toolkit'); ?></p>
            </div>
            <div class="wpat-col-right">
                <div class="wpat-img-totals">
                    <div class="wpat-img-total">
                        <span class="wpat-img-total-num" data-total="sources"><?php echo esc_html(number_format_i18n($img_stats['sources'])); ?></span>
                        <span class="wpat-img-total-label"><?php esc_html_e('arquivos com versão otimizada', 'wp-admin-toolkit'); ?></span>
                    </div>
                    <div class="wpat-img-total">
                        <span class="wpat-img-total-num" data-total="saved"><?php echo esc_html(size_format($img_saved_bytes, 1) ?: '0 B'); ?></span>
                        <span class="wpat-img-total-label"><?php esc_html_e('economizados', 'wp-admin-toolkit'); ?></span>
                    </div>
                    <div class="wpat-img-total">
                        <span class="wpat-img-total-num" data-total="pct"><?php echo esc_html($img_saved_pct); ?>%</span>
                        <span class="wpat-img-total-label"><?php esc_html_e('menor que os originais', 'wp-admin-toolkit'); ?></span>
                    </div>
                </div>

                <div class="wpat-img-log-wrap">
                    <table class="wpat-img-log-table">
                        <thead>
                            <tr>
                                <th><?php esc_html_e('Quando', 'wp-admin-toolkit'); ?></th>
                                <th><?php esc_html_e('Arquivo', 'wp-admin-toolkit'); ?></th>
                                <th><?php esc_html_e('Formato', 'wp-admin-toolkit'); ?></th>
                                <th class="num"><?php esc_html_e('Antes', 'wp-admin-toolkit'); ?></th>
                                <th class="num"><?php esc_html_e('Depois', 'wp-admin-toolkit'); ?></th>
                                <th><?php esc_html_e('Resultado', 'wp-admin-toolkit'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$img_log) : ?>
                                <tr class="wpat-img-log-empty"><td colspan="6"><?php esc_html_e('Nenhum registro ainda.', 'wp-admin-toolkit'); ?></td></tr>
                            <?php else : foreach ($img_log as $entry) :
                                $entry_status = isset($entry['status']) ? (string) $entry['status'] : '';
                                $entry_file   = isset($entry['file']) ? (string) $entry['file'] : '';
                            ?>
                                <tr>
                                    <td class="nowrap"><?php echo esc_html(wp_date('d/m H:i', (int) ($entry['t'] ?? 0))); ?></td>
                                    <td class="file" title="<?php echo esc_attr($entry_file); ?>"><?php echo esc_html($entry_file !== '' ? wp_basename($entry_file) : '—'); ?></td>
                                    <td><?php echo esc_html(!empty($entry['format']) ? strtoupper($entry['format']) : '—'); ?></td>
                                    <td class="num"><?php echo !empty($entry['before']) ? esc_html(size_format((int) $entry['before'], 1)) : '—'; ?></td>
                                    <td class="num"><?php echo !empty($entry['after']) ? esc_html(size_format((int) $entry['after'], 1)) : '—'; ?></td>
                                    <td>
                                        <span class="wpat-img-log-status is-<?php echo esc_attr($entry_status); ?>"><?php echo esc_html($img_log_labels[$entry_status] ?? $entry_status); ?></span>
                                        <?php if (!empty($entry['msg'])) : ?>
                                            <span class="wpat-img-log-msg"><?php echo esc_html($entry['msg']); ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>

                <button type="button" class="button-link wpat-img-clear-log" data-img-action="clear-log"><?php esc_html_e('Limpar log', 'wp-admin-toolkit'); ?></button>
            </div>
        </div>
    </div>

</div>
</div>
