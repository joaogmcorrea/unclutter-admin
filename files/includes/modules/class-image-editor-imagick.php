<?php
/**
 * Editor Imagick usado SÓ durante a gravação dos sidecars (WPAT_Image_Optimizer
 * troca o editor do core por este via filtro wp_image_editors, e desfaz em seguida).
 *
 * Por quê: o strip_meta() do core NÃO serve para nós — ele protege de propósito os
 * perfis exif, iptc e xmp (copyright/orientação) e só roda ao redimensionar. O
 * sidecar sairia com GPS, câmera etc. do original. Aqui todo save remove todos os
 * metadados e mantém só o perfil de cor ICC (sem ele as cores mudam em imagens
 * wide-gamut). O GD já descarta metadados naturalmente.
 */

if (!defined('ABSPATH')) {
    exit;
}

// Declaração condicional (dentro do if, nunca "hoisted"): a classe-mãe só existe
// depois que _wp_image_editor_choose() faz o require dos editores do core. O
// filtro do otimizador só pede esta classe nesse momento.
if (class_exists('WP_Image_Editor_Imagick', false) && !class_exists('WPAT_Image_Editor_Imagick', false)) {

    class WPAT_Image_Editor_Imagick extends WP_Image_Editor_Imagick {

        protected function _save($image, $filename = null, $mime_type = null) {
            if ($image instanceof Imagick) {
                try {
                    $icc = null;
                    $profiles = $image->getImageProfiles('icc', true);
                    if (!empty($profiles['icc'])) {
                        $icc = $profiles['icc'];
                    }
                    // stripImage remove perfis (EXIF, XMP, IPTC/8BIM) e comentários.
                    $image->stripImage();
                    if ($icc !== null) {
                        $image->profileImage('icc', $icc);
                    }
                } catch (Exception $e) {
                    // Falha no strip não impede gerar o sidecar; o lote registra o tamanho.
                }
            }
            return parent::_save($image, $filename, $mime_type);
        }
    }
}
