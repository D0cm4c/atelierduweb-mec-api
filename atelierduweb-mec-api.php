<?php
/**
 * Plugin Name: Atelier du Web — MEC API
 * Description: Expose les données de M.E. Calendar (organisateur, lieu, tarif, places restantes, étiquettes, inscriptions) et pousse les réservations vers l'application Gimaweb — pour la gestion des membres de l'Atelier du Web.
 * Version: 0.6.0
 * Author: Atelier du Web
 * License: GPL-2.0-or-later
 * Text Domain: adw-mecapi
 *
 * Garanties (site en production) :
 *   - Lecture seule : aucune écriture en base, aucun fichier modifié
 *     (seule l'option « adw_mecapi_settings » + les curseurs de push
 *     « adw_mecapi_push_* » sont écrits, via les réglages/le cron).
 *   - Hooks : « rest_api_init », « wp_footer » (préfill, seulement si
 *     paramètres adw_*), « template_redirect » (modale), cron, admin.
 *   - Toute donnée manquante → « null » propre, jamais d'erreur PHP.
 *   - L'endpoint inscriptions (module 5) est DÉSACTIVÉ par défaut et
 *     protégé par un secret : jamais appelé depuis un navigateur.
 *
 * @package ADW_MECAPI
 */

if (!defined('ABSPATH')) {
    return;
}

define('ADW_MECAPI_VERSION', '0.6.0');

require_once plugin_dir_path(__FILE__) . 'includes/module-organizer.php';
require_once plugin_dir_path(__FILE__) . 'includes/module-location.php';
require_once plugin_dir_path(__FILE__) . 'includes/module-price.php';
require_once plugin_dir_path(__FILE__) . 'includes/module-spots.php';
require_once plugin_dir_path(__FILE__) . 'includes/module-bookings.php';
require_once plugin_dir_path(__FILE__) . 'includes/module-labels.php';
require_once plugin_dir_path(__FILE__) . 'includes/module-prefill.php';
require_once plugin_dir_path(__FILE__) . 'includes/module-push.php';
require_once plugin_dir_path(__FILE__) . 'includes/settings.php';

/**
 * Activation : réglages par défaut (aucune table créée, aucune donnée modifiée).
 */
function adw_mecapi_activate() {
    $defaults = array(
        'module_organizer' => 1,
        'module_location' => 1,
        'module_price' => 1,
        'module_spots' => 1,
        'module_prefill' => 1,
        'module_bookings' => 0, // Désactivé par défaut — nécessite un secret.
        'bookings_secret' => '',
        'member_field_id' => 26, // Champ « reg » du n° de membre (vérifié sur le site).
        'push_enabled' => 0,
        'push_url' => '',
        'push_secret' => '',
    );
    $existing = get_option('adw_mecapi_settings', array());
    if (!is_array($existing)) {
        $existing = array();
    }
    update_option('adw_mecapi_settings', wp_parse_args($existing, $defaults));
    adw_mecapi_push_schedule();
}
register_activation_hook(__FILE__, 'adw_mecapi_activate');

/**
 * Désactivation : supprime le cron de push. Rollback = désactiver le plugin.
 */
function adw_mecapi_deactivate() {
    adw_mecapi_push_unschedule();
}
register_deactivation_hook(__FILE__, 'adw_mecapi_deactivate');

/**
 * Réécrit les clés manquantes des réglages au chargement (installations
 * existantes créées avant la v0.6.0).
 */
function adw_mecapi_ensure_defaults() {
    $settings = get_option('adw_mecapi_settings', array());
    if (!is_array($settings)) {
        return;
    }
    $defaults = array(
        'member_field_id' => 26,
        'push_enabled' => 0,
        'push_url' => '',
        'push_secret' => '',
    );
    $changed = false;
    foreach ($defaults as $key => $value) {
        if (!array_key_exists($key, $settings)) {
            $settings[$key] = $value;
            $changed = true;
        }
    }
    if ($changed) {
        update_option('adw_mecapi_settings', $settings);
    }
}
add_action('init', 'adw_mecapi_ensure_defaults');

/**
 * Règle le push : le cron ne tourne que si le module est activé.
 */
function adw_mecapi_push_gate() {
    if (adw_mecapi_setting('push_enabled')) {
        adw_mecapi_push_schedule();
    }
}
add_action('init', 'adw_mecapi_push_gate');

/**
 * Réglages du plugin (helper partagé par tous les modules).
 *
 * @param string $key Clé de réglage.
 * @return mixed Valeur du réglage (false si module inconnu).
 */
function adw_mecapi_setting($key) {
    $settings = get_option('adw_mecapi_settings', array());
    return isset($settings[$key]) ? $settings[$key] : false;
}
