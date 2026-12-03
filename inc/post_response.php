<?php
/**
 * Endpoint legacy llamado desde el cPanel (servidor a servidor).
 *
 * Se conserva la URL y las acciones porque el cPanel las invoca directamente:
 *   - idx_update_building: actualiza metadatos de un edificio.
 *   - sync_cpanel_wp:      dispara la sincronizacion cPanel -> WordPress.
 *   - (otra accion):       calculadora de hipoteca (sin uso en el front actual).
 *
 * Seguridad (2026-12):
 *   - Todo el SQL usa $wpdb->update / insert / prepare (antes: SQL injection sin autenticar).
 *   - Valores sanitizados por tipo.
 *   - Ya no escribe respuesta.txt en el DOCUMENT_ROOT.
 *   - Solo acepta POST.
 * Pendiente: autenticar la llamada del cPanel (ver PENDIENTES.md).
 */

if (!defined('ABSPATH')) {
    define('WP_USE_THEMES', false);
    require_once dirname(dirname(dirname(dirname(dirname(__FILE__))))) . '/wp-load.php';
}

global $wpdb;

if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST') {
    status_header(405);
    header('Allow: POST');
    exit;
}

function calculateMortgage($sale_price, $down_percent, $year_term, $annual_interest_percent)
{
    $monthly_factor        = 0;
    $month_term            = $year_term * 12;
    $down_payment          = $sale_price * ($down_percent / 100);
    $annual_interest_rate  = $annual_interest_percent / 100;
    $monthly_interest_rate = $annual_interest_rate / 12;
    $financing_price       = $sale_price - $down_payment;
    $base_rate             = 1 + $monthly_interest_rate;
    $denominator           = $base_rate;

    for ($i = 0; $i < $month_term; $i++) {
        $monthly_factor += (1 / $denominator);
        $denominator    *= $base_rate;
    }

    $monthly_payment = $monthly_factor > 0 ? $financing_price / $monthly_factor : 0;
    $pmi_per_month   = 0;

    if ($down_percent < 20) {
        $pmi_per_month = 55 * ($financing_price / 100000);
    }

    $total_monthly = $monthly_payment + $pmi_per_month;

    return array(
        'mortgage'      => number_format($financing_price, 0),
        'down_payment'  => number_format($down_payment, 0),
        'monthly'       => number_format($monthly_payment, 2),
        'total_monthly' => number_format($total_monthly, 2)
    );
}

$action = isset($_POST['action']) ? sanitize_key(wp_unslash($_POST['action'])) : '';

if ($action === 'idx_update_building') {
    $post_text = function ($key) {
        return isset($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
    };
    $post_coord = function ($key) {
        $value = isset($_POST[$key]) ? trim(wp_unslash($_POST[$key])) : '';
        return is_numeric($value) ? (string) (float) $value : '';
    };

    $codebuild = $post_text('codebuild');
    $photo     = isset($_POST['photo']) ? esc_url_raw(wp_unslash($_POST['photo'])) : '';

    if ($codebuild === '') {
        status_header(400);
        exit;
    }

    $item_building_cod = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT p.ID, IF(thumb.meta_value IS NULL, '0', '1') AS thumb, thumb.meta_value AS thumb_post
               FROM {$wpdb->posts} p
         INNER JOIN {$wpdb->postmeta} meta
                 ON meta.post_id = p.ID AND meta.meta_key = 'dgt_tg_idxboost_building' AND meta.meta_value = %s
          LEFT JOIN {$wpdb->postmeta} thumb
                 ON thumb.post_id = p.ID AND thumb.meta_key = 'dgt_extra_gallery'
              LIMIT 1",
            $codebuild
        ),
        ARRAY_A
    );

    if (!empty($item_building_cod)) {
        $building_id = absint($item_building_cod['ID']);

        // Mismo comportamiento que antes: solo UPDATE de metas existentes.
        $fields = array(
            'dgt_year_building' => $post_text('year'),
            'dgt_extra_unit'    => $post_text('units'),
            'dgt_tg_gallery'    => $photo,
            'dgt_extra_lat'     => $post_coord('lat'),
            'dgt_extra_lng'     => $post_coord('lng'),
            'dgt_extra_floor'   => $post_text('floor'),
            'dgt_extra_address' => $post_text('address'),
        );

        foreach ($fields as $meta_key => $meta_value) {
            $wpdb->update(
                $wpdb->postmeta,
                array('meta_value' => $meta_value),
                array('post_id' => $building_id, 'meta_key' => $meta_key),
                array('%s'),
                array('%d', '%s')
            );
        }

        /*IMAGEN_SINCRONIZAR*/
        if ($item_building_cod['thumb'] == '1') {
            $wpdb->update(
                $wpdb->posts,
                array('guid' => $photo),
                array('ID' => absint($item_building_cod['thumb_post'])),
                array('%s'),
                array('%d')
            );
            clean_post_cache(absint($item_building_cod['thumb_post']));
        } elseif ($photo !== '') {
            $insert_image_post = wp_insert_post(array(
                'post_title'   => '',
                'post_status'  => 'inherit',
                'post_name'    => '',
                'post_content' => '',
                'post_author'  => '2',
                'post_type'    => 'tg_image',
                'guid'         => $photo
            ));

            if ($insert_image_post && !is_wp_error($insert_image_post)) {
                $wpdb->insert(
                    $wpdb->postmeta,
                    array('post_id' => $building_id, 'meta_key' => 'dgt_extra_gallery', 'meta_value' => (string) $insert_image_post),
                    array('%d', '%s', '%s')
                );
                $wpdb->insert(
                    $wpdb->postmeta,
                    array('post_id' => $building_id, 'meta_key' => 'dgt_tg_gallery', 'meta_value' => $photo),
                    array('%d', '%s', '%s')
                );
            }
        }/*IMAGEN_SINCRONIZAR*/

        wp_cache_delete($building_id, 'post_meta');
    }

    exit;
} elseif ($action === 'sync_cpanel_wp') {
    $sync_data = flex_idx_connect_fn(true);

    // CMS-659: ejecuta de forma sincrona y selectiva (in-process, sin
    // loopback HTTP a wp-cron.php) los eventos de refresh de cache
    // pendientes -- header_footer/menu/seo/theme_settings -- como
    // complemento manual/bajo demanda a este sync de cPanel -> WordPress.
    // No dispara ningun otro cron job ajeno que pudiera estar vencido.
    if (function_exists('idxboost_cms_run_pending_cache_events')) {
        idxboost_cms_run_pending_cache_events();
    }

    echo wp_json_encode($sync_data);
    exit;
} elseif ($action !== '') {
    $read_number = function ($key) {
        return isset($_POST[$key]) ? trim(wp_unslash($_POST[$key])) : '';
    };

    $sale_price              = $read_number('purchase_price');
    $down_percent            = $read_number('down_payment');
    $year_term               = $read_number('year_term');
    $annual_interest_percent = $read_number('interest_rate');

    // year_term acotado: antes un valor enorme dejaba el loop corriendo (DoS).
    if (
        !is_numeric($sale_price) || !is_numeric($down_percent) ||
        !is_numeric($year_term) || !is_numeric($annual_interest_percent) ||
        $year_term < 1 || $year_term > 50
    ) {
        header('HTTP/1.1 400 Invalid number!');
        exit;
    }

    $response = calculateMortgage((float) $sale_price, (float) $down_percent, (int) $year_term, (float) $annual_interest_percent);

    header('Content-Type: application/json; charset=utf-8');
    echo wp_json_encode($response);
    exit;
}
