<?php
/**
 * Module 3 — Places restantes (libres / vendues)
 *
 * Ajoute le champ « mec_availability » aux événements « mec-events » de
 * l'API REST publique.
 *
 * Source VÉRIFIÉE sur atelierduweb.be (exports WXR du 03/12/2026) :
 * la limite de réservations vit dans la postmeta « mec_booking » (tableau
 * sérialisé MEC) : « bookings_limit_unlimited » = '1' → illimité, sinon
 * « bookings_limit » = plafond. La meta « mec_total_bookings_limit »
 * N'EXISTE PAS sur ce site : elle n'est gardée que comme repli.
 *
 * Vendu = somme des participants des bookings « mec-books » (meta
 * « mec_event_id » = l'événement), meta « mec_bookings_count » si présente,
 * sinon count(mec_attendees), min. 1.
 *
 * Lecture seule. Activable/désactivable dans Réglages → ADW MEC API.
 *
 * @package ADW_MECAPI
 */

if (!defined('ABSPATH')) {
    return;
}

add_action('rest_api_init', 'adw_mecapi_spots_register');

/**
 * Enregistre le champ REST si le module est actif.
 */
function adw_mecapi_spots_register() {
    if (!adw_mecapi_setting('module_spots')) {
        return;
    }

    register_rest_field('mec-events', 'mec_availability', array(
        'get_callback' => 'adw_mecapi_get_availability',
        'schema' => array(
            'description' => 'Disponibilité de l\'événement (module 3).',
            'type' => 'object',
        ),
    ));
}

/**
 * Lit la limite de réservations d'un événement.
 *
 * @param int $post_id ID de l'événement.
 * @return array|null Tableau array('limit' => int|null, 'on' => bool) —
 *                    limit null = illimité ; on false = module booking non configuré.
 */
function adw_mecapi_event_booking_limit($post_id) {
    $raw = get_post_meta($post_id, 'mec_booking', true);
    $booking = is_string($raw) ? maybe_unserialize($raw) : $raw;

    if (is_array($booking) && !empty($booking)) {
        $unlimited = isset($booking['bookings_limit_unlimited'])
            && (string) $booking['bookings_limit_unlimited'] === '1';
        $limit = isset($booking['bookings_limit']) ? (int) $booking['bookings_limit'] : 0;
        return array(
            'on' => true,
            'limit' => (!$unlimited && $limit > 0) ? $limit : null,
        );
    }

    // Repli : meta MEC plus ancienne (absente sur atelierduweb.be mais gardée
    // pour compatibilité avec d'autres installations MEC).
    $legacy = (int) get_post_meta($post_id, 'mec_total_bookings_limit', true);
    if ($legacy > 0) {
        return array('on' => true, 'limit' => $legacy);
    }

    return array('on' => false, 'limit' => null);
}

/**
 * Nombre de places déjà vendues pour un événement (somme des participants
 * des bookings publiés/en attente).
 *
 * @param int $post_id ID de l'événement.
 * @return int
 */
function adw_mecapi_event_booked_count($post_id) {
    $bookings = get_posts(array(
        'post_type' => 'mec-books',
        'post_status' => array('publish', 'pending', 'new'),
        'posts_per_page' => -1,
        'fields' => 'ids',
        'meta_key' => 'mec_event_id',
        'meta_value' => $post_id,
    ));

    $booked = 0;
    foreach ($bookings as $booking_id) {
        $count = (int) get_post_meta($booking_id, 'mec_bookings_count', true);
        if ($count <= 0) {
            $attendees = get_post_meta($booking_id, 'mec_attendees', true);
            $attendees = is_string($attendees) ? maybe_unserialize($attendees) : $attendees;
            $count = is_array($attendees) ? count($attendees) : 0;
        }
        $booked += max(1, $count);
    }

    return $booked;
}

/**
 * Retourne limit/booked/left/full, ou null si l'événement n'utilise pas le
 * module booking MEC.
 *
 * @param array $post_arr Données du post transmises par l'API REST.
 * @return array|null
 */
function adw_mecapi_get_availability($post_arr) {
    $post_id = isset($post_arr['id']) ? (int) $post_arr['id'] : 0;
    if (!$post_id) {
        return null;
    }

    $info = adw_mecapi_event_booking_limit($post_id);
    if (empty($info['on'])) {
        return null;
    }

    $limit = $info['limit'];
    $booked = adw_mecapi_event_booked_count($post_id);
    $left = ($limit === null) ? null : max(0, $limit - $booked);

    return array(
        'limit' => $limit,
        'booked' => $booked,
        'left' => $left,
        'full' => ($limit !== null && $left === 0),
        'unlimited' => ($limit === null),
    );
}
