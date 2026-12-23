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
    'webp' => ['title' => 'WebP', 'help' => __('Supported by all current browsers. Fast to generate.', 'unclutter-admin')],
    'avif' => ['title' => 'AVIF', 'help' => __('Smaller files than WebP, but much slower to generate.', 'unclutter-admin')],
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
                <h4><?php esc_html_e('Formats', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Generates WebP and/or AVIF versions next to each file (e.g. photo.jpg.webp). The original JPG/PNG/GIF and the WordPress thumbnails are never changed.', 'unclutter-admin'); ?></p>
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
                                <span class="wpat-img-badge is-ok"><?php esc_html_e('supported', 'unclutter-admin'); ?></span>
                            <?php else : ?>
                                <span class="wpat-img-badge is-off"><?php esc_html_e('not supported on this server', 'unclutter-admin'); ?></span>
                            <?php endif; ?>
                        </div>
                        <p class="wpat-img-help"><?php echo esc_html($fmt_info['help']); ?></p>
                        <div class="wpat-range-field wpat-img-quality">
                            <label class="wpat-img-quality-label" for="<?php echo esc_attr($quality_id); ?>"><?php esc_html_e('Quality', 'unclutter-admin'); ?></label>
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
                    <span><?php esc_html_e('If the generated version is not smaller than the original, it is discarded ("no gain"). Changed the quality? Use "Re-optimize all" to rebuild the existing versions.', 'unclutter-admin'); ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Seção: No upload -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('On upload', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Optimizes each image right after WordPress generates the thumbnails (also when regenerating thumbnails). Very large images may stay pending for the batch.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox" name="enabled" value="1" <?php checked(!empty($img_options['enabled'])); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Optimize automatically on upload', 'unclutter-admin'); ?></span>
                </label>

                <div class="wpat-field wpat-img-field">
                    <label class="wpat-checkbox">
                        <input type="checkbox" name="optimize_thumbnails" value="1" <?php checked(!empty($img_options['optimize_thumbnails'])); ?>>
                        <span class="wpat-checkbox-mark"></span>
                        <span class="wpat-checkbox-label"><?php esc_html_e('Include thumbnails (all generated sizes + original)', 'unclutter-admin'); ?></span>
                    </label>
                    <p class="wpat-img-help wpat-img-indent"><?php esc_html_e('Unchecked: only the main file gets optimized versions.', 'unclutter-admin'); ?></p>
                </div>

                <div class="wpat-field wpat-img-field">
                    <label class="wpat-checkbox">
                        <input type="checkbox" name="resize_enabled" id="wpat_img_resize_enabled" value="1" <?php checked(!empty($img_options['resize_enabled'])); ?>>
                        <span class="wpat-checkbox-mark"></span>
                        <span class="wpat-checkbox-label"><?php esc_html_e('Limit the size of large images', 'unclutter-admin'); ?></span>
                    </label>
                    <div class="wpat-img-resize-field wpat-img-indent" <?php echo empty($img_options['resize_enabled']) ? 'hidden' : ''; ?>>
                        <label class="wpat-label" for="wpat_img_max_dimension"><?php esc_html_e('Maximum long edge', 'unclutter-admin'); ?></label>
                        <div class="wpat-img-inline">
                            <input type="number" class="wpat-img-number" name="max_dimension" id="wpat_img_max_dimension" min="100" max="8192" step="1" value="<?php echo esc_attr($img_options['max_dimension']); ?>">
                            <span class="wpat-img-unit">px</span>
                        </div>
                    </div>
                    <p class="wpat-img-help wpat-img-indent"><?php esc_html_e('Uses WordPress\'s own feature: the original is kept and the site uses a "-scaled" copy. Unchecked = WordPress default (2560 px). Applies to new uploads; WordPress does not scale down PNGs.', 'unclutter-admin'); ?></p>
                </div>
            </div>
        </div>
    </div>

    <!-- Seção: Metadados -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Metadata', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Phone photos carry location (GPS), camera model and other data that become public along with the image.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-checkbox">
                    <input type="checkbox" name="strip_exif" value="1" <?php checked(!empty($img_options['strip_exif'])); ?>>
                    <span class="wpat-checkbox-mark"></span>
                    <span class="wpat-checkbox-label"><?php esc_html_e('Remove EXIF, XMP and IPTC from JPEGs', 'unclutter-admin'); ?></span>
                </label>
                <p class="wpat-img-help wpat-img-indent"><?php esc_html_e('Applies to new uploads even with "Optimize automatically on upload" off. For images already in the library, removal runs through the batch ("Optimize pending"), which needs at least one format checked.', 'unclutter-admin'); ?></p>
                <div class="wpat-field-note">
                    <span class="dashicons dashicons-info"></span>
                    <span><?php esc_html_e('No quality loss: only the metadata blocks are removed, the image is not recompressed (the color profile is kept). Photos with an EXIF orientation other than 1 are skipped, since they would appear rotated without the tag. WebP/AVIF versions never carry metadata, with or without this option.', 'unclutter-admin'); ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Seção: GIF animado -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Animated GIF', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Static GIFs are optimized like any other image. For animated ones, choose what to do.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <select name="animated_gif" id="wpat_img_animated_gif" class="wpat-img-select">
                    <option value="skip" <?php selected($img_options['animated_gif'], 'skip'); ?>><?php esc_html_e('Skip (keep only the GIF)', 'unclutter-admin'); ?></option>
                    <option value="webp" <?php selected($img_options['animated_gif'], 'webp'); ?>><?php esc_html_e('Generate animated WebP', 'unclutter-admin'); ?></option>
                </select>
                <?php if (!$img_anim_ok) : ?>
                    <span class="wpat-img-badge is-off"><?php esc_html_e('Imagick with WebP unavailable: animated GIFs will be skipped', 'unclutter-admin'); ?></span>
                <?php endif; ?>
                <p class="wpat-img-help"><?php esc_html_e('Animated WebP requires the Imagick extension and preserves each frame\'s timing and the loop.', 'unclutter-admin'); ?></p>
            </div>
        </div>
    </div>

    <!-- Seção: Exclusões -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Exclusions', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Images that should not get optimized versions.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <div class="wpat-field">
                    <label class="wpat-label" for="wpat_img_exclude_patterns"><?php esc_html_e('File name patterns (one per line)', 'unclutter-admin'); ?></label>
                    <textarea name="exclude_patterns"
                              id="wpat_img_exclude_patterns"
                              class="wpat-img-textarea"
                              rows="4"
                              spellcheck="false"
                              placeholder="<?php echo esc_attr("logo-*\n*-nooptimize.*"); ?>"><?php echo esc_textarea($img_options['exclude_patterns']); ?></textarea>
                    <p class="wpat-img-help"><?php esc_html_e('"*" matches any sequence; case does not matter. Compares only with the file name, without the folder.', 'unclutter-admin'); ?></p>
                </div>

                <div class="wpat-field">
                    <label class="wpat-label" for="wpat_img_exclude_min_kb"><?php esc_html_e('Skip files smaller than', 'unclutter-admin'); ?></label>
                    <div class="wpat-img-inline">
                        <input type="number" class="wpat-img-number" name="exclude_min_kb" id="wpat_img_exclude_min_kb" min="0" max="102400" step="1" value="<?php echo esc_attr($img_options['exclude_min_kb']); ?>">
                        <span class="wpat-img-unit">KB</span>
                    </div>
                    <p class="wpat-img-help"><?php esc_html_e('0 = optimize all. Applies per file (small thumbnails are skipped too).', 'unclutter-admin'); ?></p>
                </div>

                <div class="wpat-field-note">
                    <span class="dashicons dashicons-info"></span>
                    <span><?php esc_html_e('To exclude a specific image, check "Do not optimize this image" in the attachment details in the Media Library.', 'unclutter-admin'); ?></span>
                </div>
            </div>
        </div>
    </div>

    <!-- Seção: Entrega -->
    <div class="wpat-section">
        <div class="wpat-row">
            <div class="wpat-col-left">
                <h4><?php esc_html_e('Delivery', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('How the site serves the optimized versions to visitors.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <label class="wpat-toggle">
                    <input type="checkbox" name="delivery_picture" value="1" <?php checked(!empty($img_options['delivery_picture'])); ?>>
                    <span class="wpat-toggle-slider"></span>
                    <span class="wpat-toggle-label"><?php esc_html_e('Serve through <picture> (AVIF → WebP → original)', 'unclutter-admin'); ?></span>
                </label>
                <p class="wpat-img-help"><?php esc_html_e('The browser picks the best format it supports; older ones still get the original. Turning this off only stops the delivery: the files stay on disk.', 'unclutter-admin'); ?></p>

                <div class="wpat-field wpat-img-field">
                    <label class="wpat-label" for="wpat_img_lazy_eager_count"><?php esc_html_e('Top images without lazy loading', 'unclutter-admin'); ?></label>
                    <div class="wpat-img-inline">
                        <input type="number" class="wpat-img-number" name="lazy_eager_count" id="wpat_img_lazy_eager_count" min="0" max="20" step="1" placeholder="3" value="<?php echo esc_attr($img_options['lazy_eager_count']); ?>">
                        <span class="wpat-img-unit"><?php esc_html_e('images', 'unclutter-admin'); ?></span>
                    </div>
                    <p class="wpat-img-help"><?php esc_html_e('WordPress already applies loading="lazy" natively; here you only adjust how many of the first images on the page load without it. Empty = WordPress default (3).', 'unclutter-admin'); ?></p>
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
                <h4><?php esc_html_e('Bulk optimization', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Processes the existing library in small batches. You can close the page: progress is saved on each image and "Optimize pending" picks up where it stopped (including a "Re-optimize all" run).', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <div class="wpat-img-counters">
                    <?php
                    $img_counter_labels = [
                        'total'     => __('Eligible images', 'unclutter-admin'),
                        'optimized' => __('Optimized images', 'unclutter-admin'),
                        'pending'   => __('Pending images', 'unclutter-admin'),
                        'excluded'  => __('Excluded images', 'unclutter-admin'),
                        'skipped'   => __('Skipped images', 'unclutter-admin'),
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
                        <span class="dashicons dashicons-images-alt2"></span><?php esc_html_e('Optimize pending', 'unclutter-admin'); ?>
                    </button>
                    <button type="button" class="button" data-img-action="force">
                        <span class="dashicons dashicons-update"></span><?php esc_html_e('Re-optimize all', 'unclutter-admin'); ?>
                    </button>
                    <button type="button" class="button wpat-img-btn-danger" data-img-action="remove">
                        <span class="dashicons dashicons-trash"></span><?php esc_html_e('Remove optimized versions', 'unclutter-admin'); ?>
                    </button>
                </div>

                <div class="wpat-img-progress" hidden>
                    <div class="wpat-img-progress-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span></span></div>
                    <div class="wpat-img-progress-meta">
                        <span class="wpat-img-progress-text"></span>
                        <span class="wpat-img-progress-buttons">
                            <button type="button" class="button button-small" data-img-action="pause"><?php esc_html_e('Pause', 'unclutter-admin'); ?></button>
                            <button type="button" class="button button-small" data-img-action="cancel"><?php esc_html_e('Cancel', 'unclutter-admin'); ?></button>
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
                <h4><?php esc_html_e('Log', 'unclutter-admin'); ?></h4>
                <p><?php esc_html_e('Last 50 entries (the history keeps 300). The totals reflect the optimized versions that exist now, comparing each file with the smallest version generated.', 'unclutter-admin'); ?></p>
            </div>
            <div class="wpat-col-right">
                <div class="wpat-img-totals">
                    <div class="wpat-img-total">
                        <span class="wpat-img-total-num" data-total="sources"><?php echo esc_html(number_format_i18n($img_stats['sources'])); ?></span>
                        <span class="wpat-img-total-label"><?php esc_html_e('files with an optimized version', 'unclutter-admin'); ?></span>
                    </div>
                    <div class="wpat-img-total">
                        <span class="wpat-img-total-num" data-total="saved"><?php echo esc_html(size_format($img_saved_bytes, 1) ?: '0 B'); ?></span>
                        <span class="wpat-img-total-label"><?php esc_html_e('saved', 'unclutter-admin'); ?></span>
                    </div>
                    <div class="wpat-img-total">
                        <span class="wpat-img-total-num" data-total="pct"><?php echo esc_html($img_saved_pct); ?>%</span>
                        <span class="wpat-img-total-label"><?php esc_html_e('smaller than the originals', 'unclutter-admin'); ?></span>
                    </div>
                </div>

                <div class="wpat-img-log-wrap">
                    <table class="wpat-img-log-table">
                        <thead>
                            <tr>
                                <th><?php esc_html_e('When', 'unclutter-admin'); ?></th>
                                <th><?php esc_html_e('File', 'unclutter-admin'); ?></th>
                                <th><?php esc_html_e('Format', 'unclutter-admin'); ?></th>
                                <th class="num"><?php esc_html_e('Before', 'unclutter-admin'); ?></th>
                                <th class="num"><?php esc_html_e('After', 'unclutter-admin'); ?></th>
                                <th><?php esc_html_e('Result', 'unclutter-admin'); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$img_log) : ?>
                                <tr class="wpat-img-log-empty"><td colspan="6"><?php esc_html_e('No entries yet.', 'unclutter-admin'); ?></td></tr>
                            <?php else : foreach ($img_log as $entry) :
                                $entry_status = isset($entry['status']) ? (string) $entry['status'] : '';
                                $entry_file   = isset($entry['file']) ? (string) $entry['file'] : '';
                            ?>
                                <tr>
                                    <td class="nowrap"><?php echo esc_html(wp_date(WPAT_Image_Optimizer::log_date_format(), (int) ($entry['t'] ?? 0))); ?></td>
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

                <button type="button" class="button-link wpat-img-clear-log" data-img-action="clear-log"><?php esc_html_e('Clear log', 'unclutter-admin'); ?></button>
            </div>
        </div>
    </div>

</div>
</div>
