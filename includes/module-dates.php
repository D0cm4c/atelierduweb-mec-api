<?php
/**
 * Module 8 — Dates réelles des occurrences MEC
 *
 * Ajoute le champ « mec_dates » aux événements « mec-events » de l'API REST
 * publique : liste des dates d'occurrence (YYYY-MM-DD), calculée depuis les
 * postmeta MEC (mec_start_date, mec_in_days, mec_repeat) — PAS depuis le texte
 * libre de la fiche (où une année manquante serait lue comme l'année courante).
 *
 * Gimaweb (v1.6.12) prend ce champ en PRIORITÉ sur l'extrait pour classer les
 * formations (à venir / passées) et poser les créneaux.
 *
 * Lecture seule. Toujours actif (champ public en lecture seule, comme les autres).
 *
 * @package ADW_MECAPI
 */

if (!defined('ABSPATH')) {
    return;
}

add_action('rest_api_init', 'adw_mecapi_dates_register');

/**
 * Enregistre le champ REST mec_dates sur mec-events.
 */
function adw_mecapi_dates_register() {
    register_rest_field('mec-events', 'mec_dates', array(
        'get_callback' => 'adw_mecapi_dates_field',
        'schema' => array(
            'type' => 'array',
            'items' => array('type' => 'string', 'format' => 'date'),
        ),
    ));
}

/**
 * Calcule les dates d'occurrence d'un événement MEC.
 *
 * - 1re occurrence : postmeta « mec_start_date » (YYYY-MM-DD) ;
 * - jours personnalisés (répétition custom_days) : postmeta « mec_in_days »
 *   (« 2027-01-11:2027-01-11:09-30-AM:12-30-PM,… ») → on garde la date de chaque entrée ;
 * - répétition daily/weekly : on déroule depuis le début (interval, end at date
 *   ou at occurrences), plafond 200 occurrences.
 *
 * @param array $post Post WP (tableau REST).
 * @return array Liste de dates YYYY-MM-DD triées, sans doublons.
 */
function adw_mecapi_dates_field($post) {
    $id = isset($post['id']) ? (int) $post['id'] : 0;
    if (!$id) {
        return array();
    }

    $dates = array();

    $start = get_post_meta($id, 'mec_start_date', true);
    if (is_string($start) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) {
        $dates[] = $start;
    }

    // Jours personnalisés (custom_days) listés dans mec_in_days
    $in = get_post_meta($id, 'mec_in_days', true);
    if (is_string($in) && $in !== '') {
        foreach (explode(',', $in) as $part) {
            $d = trim(explode(':', trim($part))[0]);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $dates[] = $d;
            }
        }
    }

    // Répétition daily / weekly : déroulé depuis la date de début
    $repeat = get_post_meta($id, 'mec_repeat', true);
    $repeat = is_string($repeat) ? maybe_unserialize($repeat) : $repeat;
    if ($start && is_array($repeat) && !empty($repeat['status'])
        && in_array($repeat['type'], array('daily', 'weekly'), true)
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)
    ) {
        $interval = isset($repeat['interval']) ? max(1, (int) $repeat['interval']) : 1;
        $step = ($repeat['type'] === 'weekly') ? 7 * $interval : $interval;
        $end = isset($repeat['end']) ? $repeat['end'] : 'never';
        $limit = ($end === 'at_occurrences' && !empty($repeat['end_at_occurrences']))
            ? max(1, (int) $repeat['end_at_occurrences'])
            : 200;
        $until = null;
        if ($end === 'at_date' && !empty($repeat['end_at_date'])) {
            $until = strtotime((string) $repeat['end_at_date']);
        }
        $cur = strtotime($start);
        $n = 0;
        while ($cur !== false && $n < $limit && $n < 200) {
            $dates[] = date('Y-m-d', $cur);
            if ($until !== null && $cur > $until) {
                break;
            }
            $cur = strtotime('+' . $step . ' days', $cur);
            $n++;
        }
    }

    $dates = array_values(array_unique(array_filter($dates)));
    sort($dates);
    return $dates;
}
