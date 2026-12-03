<?php
/**
 * Module 7 — Push des réservations vers l'application Gimaweb
 *
 * Le serveur Gimaweb expose POST /api/bookings/upsert (protégé par
 * BOOKINGS_SECRET, header « Authorization: Bearer <secret> » ou
 * « X-ADW-Secret »). Ce module pousse les bookings « mec-books » créés ou
 * modifiés depuis le dernier envoi, toutes les 15 minutes (cron WP), et
 * sur demande depuis Réglages → ADW MEC API (« Envoyer maintenant »).
 *
 * Payload (contrat Gimaweb, server/api-bookings.js) : tableau d'objets
 *   { id, event_id, first_name, last_name, email, booked_at, status, member_no? }
 * « status » en majuscules : CONFIRMED / PENDING / CANCELED / TRASH — le
 * miroir côté serveur réagit aux annulations (CANCELED/CANCELLED/TRASH/
 * REJECTED).
 *
 * Lecture seule côté WordPress (seules les options adw_mecapi_* sont
 * écrites). Le secret ne sort jamais vers le navigateur : push serveur
 * uniquement (wp_remote_post), jamais appelé depuis le front.
 *
 * @package ADW_MECAPI
 */

if (!defined('ABSPATH')) {
    return;
}

define('ADW_MECAPI_PUSH_HOOK', 'adw_mecapi_push_cron');

add_filter('cron_schedules', 'adw_mecapi_push_cron_schedule');
add_action(ADW_MECAPI_PUSH_HOOK, 'adw_mecapi_push_cron_run');
add_action('admin_init', 'adw_mecapi_push_manual');

/**
 * Cron : ne pousse que si le module push est activé dans les réglages.
 */
function adw_mecapi_push_cron_run() {
    if (adw_mecapi_setting('push_enabled')) {
        adw_mecapi_push_run(false);
    }
}

/**
 * Ajoute un rythme de cron de 15 minutes.
 *
 * @param array $schedules Rythmes existants.
 * @return array
 */
function adw_mecapi_push_cron_schedule($schedules) {
    $schedules['adw_mecapi_15min'] = array(
        'interval' => 15 * MINUTE_IN_SECONDS,
        'display' => 'ADW MEC API — toutes les 15 minutes',
    );
    return $schedules;
}

/**
 * Programme le cron si le push est activé (idempotent).
 */
function adw_mecapi_push_schedule() {
    if (!wp_next_scheduled(ADW_MECAPI_PUSH_HOOK)) {
        wp_schedule_event(time() + 60, 'adw_mecapi_15min', ADW_MECAPI_PUSH_HOOK);
    }
}

/**
 * Supprime le cron programmé (désactivation du plugin).
 */
function adw_mecapi_push_unschedule() {
    $ts = wp_next_scheduled(ADW_MECAPI_PUSH_HOOK);
    if ($ts) {
        wp_unschedule_event($ts, ADW_MECAPI_PUSH_HOOK);
    }
    wp_clear_scheduled_hook(ADW_MECAPI_PUSH_HOOK);
}

/**
 * Enregistre le résultat du dernier push (affiché dans les réglages).
 *
 * @param array $result Résultat.
 */
function adw_mecapi_push_record($result) {
    $result['at'] = current_time('mysql', true);
    update_option('adw_mecapi_push_last', $result);
}

/**
 * Exécute un push. Appelé par le cron ou par le bouton admin.
 *
 * @param bool $full Si true, renvoie tous les bookings (test manuel), sans
 *                   tenir compte du curseur.
 * @return array Résultat array('ok', 'count', 'http', 'error').
 */
function adw_mecapi_push_run($full = false) {
    $url = trim((string) adw_mecapi_setting('push_url'));
    $secret = (string) adw_mecapi_setting('push_secret');

    if ($url === '' || $secret === '') {
        $result = array('ok' => false, 'count' => 0, 'http' => 0, 'error' => 'URL ou secret de push non configuré.');
        adw_mecapi_push_record($result);
        return $result;
    }

    $cursor = $full ? '' : (string) get_option('adw_mecapi_push_cursor', '');

    $args = array(
        'post_type' => 'mec-books',
        'post_status' => 'any',
        'posts_per_page' => 500,
        'orderby' => 'modified',
        'order' => 'ASC',
    );
    if ($cursor !== '') {
        $args['date_query'] = array(
            array('column' => 'post_modified_gmt', 'after' => $cursor, 'inclusive' => true),
        );
    }

    $bookings = get_posts($args);
    if (empty($bookings)) {
        $result = array('ok' => true, 'count' => 0, 'http' => 0, 'error' => '');
        adw_mecapi_push_record($result);
        return $result;
    }

    $payload = array();
    foreach ($bookings as $booking) {
        $p = adw_mecapi_booking_payload($booking);
        $payload[] = array(
            'id' => $p['id'],
            'event_id' => $p['event_id'],
            'first_name' => $p['first_name'],
            'last_name' => $p['last_name'],
            'email' => $p['email'],
            'booked_at' => $p['booked_at'],
            'status' => $p['status'],
            'member_no' => $p['member_no'],
        );
    }

    $response = wp_remote_post($url, array(
        'timeout' => 20,
        'headers' => array(
            'Authorization' => 'Bearer ' . $secret,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ),
        'body' => wp_json_encode($payload),
    ));

    if (is_wp_error($response)) {
        $result = array('ok' => false, 'count' => count($payload), 'http' => 0, 'error' => $response->get_error_message());
        adw_mecapi_push_record($result);
        return $result;
    }

    $http = (int) wp_remote_retrieve_response_code($response);
    $ok = ($http >= 200 && $http < 300);

    if ($ok && !$full) {
        update_option('adw_mecapi_push_cursor', gmdate('Y-m-d H:i:s'));
    }

    $result = array('ok' => $ok, 'count' => count($payload), 'http' => $http, 'error' => $ok ? '' : substr((string) wp_remote_retrieve_body($response), 0, 300));
    adw_mecapi_push_record($result);
    return $result;
}

/**
 * Bouton « Envoyer maintenant » des réglages (admin, nonce vérifié).
 */
function adw_mecapi_push_manual() {
    if (!isset($_POST['adw_mecapi_do_push'])) {
        return;
    }
    if (!current_user_can('manage_options')) {
        return;
    }
    $nonce = isset($_POST['adw_mecapi_push_nonce']) ? sanitize_key($_POST['adw_mecapi_push_nonce']) : '';
    if (!wp_verify_nonce($nonce, 'adw_mecapi_push_now')) {
        return;
    }

    $full = !empty($_POST['adw_mecapi_push_full']);
    $result = adw_mecapi_push_run($full);

    if ($result['ok']) {
        add_settings_error('adw_mecapi', 'adw_mecapi_push_ok', sprintf('Push OK : %d réservation(s) envoyée(s) (HTTP %d).', $result['count'], $result['http']), 'updated');
    } else {
        add_settings_error('adw_mecapi', 'adw_mecapi_push_err', sprintf('Push en échec : %s (HTTP %d).', $result['error'], $result['http']), 'error');
    }
}
