<?php
/**
 * Editor GD usado SÓ durante a gravação dos sidecars (WPAT_Image_Optimizer troca o
 * editor do core por este via filtro wp_image_editors, e desfaz em seguida).
 *
 * Por quê: imagewebp() e imageavif() do GD recusam imagens com paleta ("Palette
 * image not supported by webp" / "avif doesn't support palette images") e o editor
 * GD do core não converte antes de salvar. Todo GIF e todo PNG de 8 bits caem nesse
 * caso — o sidecar saía com 0 byte. Aqui a imagem é convertida para truecolor (com
 * alfa preservado) só quando o destino é WebP/AVIF; os demais formatos seguem iguais.
 */

if (!defined('ABSPATH')) {
    exit;
}

// Declaração condicional, igual à do editor Imagick: a classe-mãe só existe depois
// que _wp_image_editor_choose() faz o require dos editores do core.
if (class_exists('WP_Image_Editor_GD', false) && !class_exists('WPAT_Image_Editor_GD', false)) {

    class WPAT_Image_Editor_GD extends WP_Image_Editor_GD {

        protected function _save($image, $filename = null, $mime_type = null) {
            if (in_array($mime_type, ['image/webp', 'image/avif'], true)
                && (is_resource($image) || $image instanceof GdImage)
                && function_exists('imageistruecolor')
                && !imageistruecolor($image)
            ) {
                imagepalettetotruecolor($image);
                // Sem isto a transparência do GIF/PNG vira preto no sidecar.
                imagealphablending($image, false);
                imagesavealpha($image, true);
            }
            return parent::_save($image, $filename, $mime_type);
        }
    }
}
