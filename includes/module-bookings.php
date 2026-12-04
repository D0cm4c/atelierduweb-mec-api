<?php
/**
 * Module 5 — Inscriptions (bookings) + payload exposé à l'endpoint /inscriptions (pull Gimaweb)
 *
 * Route REST protégée : GET /wp-json/adw-mec/v1/inscriptions
 *
 * Sources VÉRIFIÉES sur atelierduweb.be (exports WXR du 03/12/2026) :
 * - les réservations sont des posts « mec-books » (194 publish / 7 trash) ;
 * - meta « mec_event_id », « mec_booking_time », « mec_attendees » (tableau
 *   sérialisé : rang 0 = inscrit principal avec name / email / reg), meta
 *   « mec_confirmed » ('1' confirmé, '0' en attente, '-1' annulé) et
 *   « mec_verified » ;
 * - PAS de meta « mec_bookings_count » sur ce site : le nombre de places =
 *   count(mec_attendees) (1 participant par booking constaté) ;
 * - le n° de membre est le champ « reg » dont l'ID est réglé dans
 *   Réglages → ADW MEC API (champ « member_field_id », défaut 26 —champ
 *   « N° de membre » du formulaire), avec détection par libellé « membre »
 *   en secours.
 *
 * ⚠️ SÉCURITÉ :
 *   - Module DÉSACTIVÉ par défaut. Activation + secret dans Réglages →
 *     ADW MEC API.
 *   - Le secret se transmet via le header « X-ADW-Secret » (pas dans
 *     l'URL, pas dans la sortie).
 *   - Usage server-to-server uniquement : JAMAIS appelé depuis un
 *     navigateur (le secret ne doit jamais apparaître côté client).
 *   - Lecture seule.
 *
 * Paramètres : ?event_id=<id>, ?since=<AAAA-MM-JJ ou ISO>, ?per_page= (défaut
 * 100, max 500), ?page= (défaut 1 — pagination réelle côté WP_Query, sinon
 * chaque page renvoyait les per_page premiers).
 *
 * @package ADW_MECAPI
 */

if (!defined('ABSPATH')) {
    return;
}

add_action('rest_api_init', 'adw_mecapi_bookings_register');

/**
 * Enregistre la route REST si le module est actif.
 */
function adw_mecapi_bookings_register() {
    if (!adw_mecapi_setting('module_bookings')) {
        return;
    }

    register_rest_route('adw-mec/v1', '/inscriptions', array(
        'methods' => 'GET',
        'callback' => 'adw_mecapi_bookings_list',
        'permission_callback' => 'adw_mecapi_bookings_permission',
        'args' => array(
            'event_id' => array(
                'type' => 'integer',
                'required' => false,
            ),
            'since' => array(
                'type' => 'string',
                'required' => false,
            ),
            'per_page' => array(
                'type' => 'integer',
                'default' => 100,
                'sanitize_callback' => 'absint',
            ),
            'page' => array(
                'type' => 'integer',
                'default' => 1,
                'sanitize_callback' => 'absint',
            ),
        ),
    ));
}

/**
 * Permission : secret obligatoire (header X-ADW-Secret), comparé en temps
 * constant. 401 si absent ou incorrect, 403 si le module est actif mais
 * qu'aucun secret n'est configuré (mauvaise configuration).
 *
 * @param WP_REST_Request $request Requête.
 * @return bool|WP_Error
 */
function adw_mecapi_bookings_permission($request) {
    $secret = (string) adw_mecapi_setting('bookings_secret');
    if ($secret === '') {
        return new WP_Error(
            'adw_mecapi_not_configured',
            'Module inscriptions actif mais aucun secret configuré.',
            array('status' => 403)
        );
    }

    $provided = $request->get_header('X-ADW-Secret');
    if ($provided === '' || $provided === null) {
        return new WP_Error(
            'adw_mecapi_missing_secret',
            'Secret manquant (header X-ADW-Secret).',
            array('status' => 401)
        );
    }

    if (!hash_equals($secret, $provided)) {
        return new WP_Error(
            'adw_mecapi_invalid_secret',
            'Secret invalide.',
            array('status' => 401)
        );
    }

    return true;
}

/**
 * Liste des inscriptions.
 *
 * @param WP_REST_Request $request Requête.
 * @return WP_REST_Response|WP_Error
 */
function adw_mecapi_bookings_list($request) {
    $event_id = $request->get_param('event_id');
    $since = $request->get_param('since');
    $per_page = min(500, max(1, (int) $request->get_param('per_page')));
    $page = max(1, (int) $request->get_param('page'));

    $args = array(
        'post_type' => 'mec-books',
        'post_status' => 'any',
        'posts_per_page' => $per_page,
        'paged' => $page,
        'orderby' => 'ID',
        'order' => 'ASC',
    );

    if ($event_id) {
        $args['meta_key'] = 'mec_event_id';
        $args['meta_value'] = (int) $event_id;
    }

    if ($since) {
        $since_utc = adw_mecapi_parse_since($since);
        if ($since_utc !== null) {
            $args['date_query'] = array(
                array('after' => $since_utc, 'inclusive' => true),
                array('column' => 'post_modified', 'after' => $since_utc, 'inclusive' => true),
                'relation' => 'OR',
            );
        } else {
            return new WP_Error(
                'adw_mecapi_bad_since',
                'Paramètre « since » invalide (format attendu : AAAA-MM-JJ ou ISO 8601).',
                array('status' => 400)
            );
        }
    }

    $bookings = get_posts($args);
    $items = array();
    foreach ($bookings as $booking) {
        $items[] = adw_mecapi_booking_payload($booking);
    }

    return rest_ensure_response(array(
        'version' => ADW_MECAPI_VERSION,
        'count' => count($items),
        'items' => $items,
    ));
}

/**
 * Convertit une date « since » (AAAA-MM-JJ ou ISO 8601) en timestamp UTC.
 * Retourne null si le format est invalide.
 *
 * @param string $since Date fournie.
 * @return int|null
 */
function adw_mecapi_parse_since($since) {
    $ts = strtotime((string) $since);
    return ($ts === false) ? null : $ts;
}

/**
 * ID du champ « reg » contenant le n° de membre (réglage, défaut 26).
 *
 * @return int
 */
function adw_mecapi_member_field_id() {
    $id = adw_mecapi_setting('member_field_id');
    $id = ($id === false || $id === '') ? 26 : (int) $id;
    return $id > 0 ? $id : 26;
}

/**
 * Découpe un nom complet « Prénom Nom » en [prénom, nom].
 *
 * @param string $name Nom complet (meta mec_attendees, rang 0).
 * @return array [first_name, last_name]
 */
function adw_mecapi_split_name($name) {
    $name = trim((string) $name);
    if ($name === '') {
        return array('', '');
    }
    $parts = preg_split('/\s+/', $name, 2);
    return array($parts[0], isset($parts[1]) ? $parts[1] : '');
}

/**
 * Statut normalisé d'un booking, compatible avec le miroir Gimaweb
 * (qui réagit à CANCELED / CANCELLED / TRASH / REJECTED en majuscules) :
 * - post trash → TRASH ;
 * - mec_confirmed = -1 → CANCELED ;
 * - mec_confirmed = 1 → CONFIRMED ;
 * - sinon → PENDING.
 *
 * @param WP_Post $booking Post booking.
 * @return string
 */
function adw_mecapi_booking_status($booking) {
    if ($booking->post_status === 'trash') {
        return 'TRASH';
    }
    $confirmed = get_post_meta((int) $booking->ID, 'mec_confirmed', true);
    if ((string) $confirmed === '-1') {
        return 'CANCELED';
    }
    if ((string) $confirmed === '1') {
        return 'CONFIRMED';
    }
    return 'PENDING';
}

/**
 * Extrait le n° de membre des champs « reg » : d'abord par libellé contenant
 * « membre » (ex. « Numéro de membre (Optionnel) »), sinon par l'ID de champ
 * réglé (défaut 26). Null si vide.
 *
 * v0.6.2 : la valeur n'est retenue QUE si elle ressemble à un n° de membre
 * (≥ 3 chiffres, préfixe « ADW » optionnel — ex. « 1234 », « ADW-1234 »).
 * Un texte libre (adresse, remarque) ne doit JAMAIS partir en member_no :
 * Gimaweb en extrairait les chiffres et pourrait matcher le mauvais membre.
 *
 * @param array $reg    Champs reg du participant (id => valeur).
 * @param array $fields Champs reg avec libellés (label => valeur).
 * @return string|null
 */
function adw_mecapi_member_no($reg, $fields) {
    $valide = function ($v) {
        if (!is_string($v) && !is_numeric($v)) {
            return null;
        }
        $v = trim((string) $v);
        return preg_match('/^(?:adw[\s-]*)?\d{3,}$/i', $v) === 1 ? $v : null;
    };
    foreach ($fields as $label => $value) {
        if (stripos((string) $label, 'membre') !== false) {
            $v = $valide($value);
            if ($v !== null) {
                return $v;
            }
        }
    }
    $fid = adw_mecapi_member_field_id();
    if (isset($reg[$fid])) {
        return $valide((string) $reg[$fid]);
    }
    return null;
}

/**
 * Construit le payload normalisé d'un booking — utilisé par l'endpoint GET
 * /inscriptions, tiré par Gimaweb (pull, X-ADW-Secret).
 *
 * @param WP_Post $booking Post « mec-books ».
 * @return array
 */
function adw_mecapi_booking_payload($booking) {
    $booking_id = (int) $booking->ID;
    $event_id = (int) get_post_meta($booking_id, 'mec_event_id', true);

    $attendees = get_post_meta($booking_id, 'mec_attendees', true);
    $attendees = is_string($attendees) ? maybe_unserialize($attendees) : $attendees;
    if (!is_array($attendees)) {
        $attendees = array();
    }

    $first = isset($attendees[0]) && is_array($attendees[0]) ? $attendees[0] : array();
    $name = isset($first['name']) ? (string) $first['name'] : '';
    $email = isset($first['email']) ? (string) $first['email'] : '';
    list($first_name, $last_name) = adw_mecapi_split_name($name);

    $count = (int) get_post_meta($booking_id, 'mec_bookings_count', true);
    if ($count <= 0) {
        $count = max(1, count($attendees));
    }

    $reg = array();
    if (isset($first['reg']) && is_array($first['reg'])) {
        $reg = $first['reg'];
    }
    $fields = adw_mecapi_label_reg_fields($event_id, $reg);
    $member_no = adw_mecapi_member_no($reg, $fields);

    $status = adw_mecapi_booking_status($booking);
    $confirmed = get_post_meta($booking_id, 'mec_confirmed', true);
    $verified = get_post_meta($booking_id, 'mec_verified', true);
    $booked_at = (string) get_post_meta($booking_id, 'mec_booking_time', true);

    return array(
        'id' => $booking_id,
        'event_id' => $event_id,
        'event_title' => $event_id ? get_the_title($event_id) : '',
        'first_name' => $first_name,
        'last_name' => $last_name,
        'name' => $name,
        'email' => $email,
        'count' => $count,
        'booked_at' => $booked_at,
        'date' => $booked_at,
        'created' => $booking->post_date_gmt,
        'modified' => $booking->post_modified_gmt,
        'status' => $status,
        'wp_status' => $booking->post_status,
        'confirmed' => ($confirmed === '' || $confirmed === null) ? null : (int) $confirmed,
        'verified' => ($verified === '' || $verified === null) ? null : (int) $verified,
        'member_no' => $member_no,
        'fields' => $fields,
    );
}

/**
 * Remplace les identifiants numériques des champs « reg » par leur libellé
 * lisible (configuré dans le formulaire MEC). Les libellés des champs
 * principaux (nom, email) sont exclus.
 *
 * @param int   $event_id ID de l'événement (0 si inconnu).
 * @param array $reg      Valeurs « reg » du participant.
 * @return array Libellé => valeur.
 */
function adw_mecapi_label_reg_fields($event_id, $reg) {
    $fields = array();
    $options = get_option('mec_options', array());
    $reg_fields = isset($options['reg_fields']) && is_array($options['reg_fields']) ? $options['reg_fields'] : array();

    // Formulaire spécifique à l'événement si l'héritage global est désactivé.
    if ($event_id) {
        $inheritance = get_post_meta($event_id, 'mec_reg_fields_global_inheritance', true);
        if ($inheritance !== '' && !(int) $inheritance) {
            $event_fields = get_post_meta($event_id, 'mec_reg_fields', true);
            if (is_array($event_fields)) {
                $reg_fields = $event_fields;
            }
        }
    }

    foreach ($reg as $field_id => $value) {
        $label = null;
        if (isset($reg_fields[$field_id]['label'])) {
            $label = (string) $reg_fields[$field_id]['label'];
        }

        if (is_array($value)) {
            $value = implode(' | ', $value);
        }

        $key = $label !== null && $label !== '' ? $label : ('champ_' . $field_id);
        $fields[$key] = (string) $value;
    }

    return $fields;
}
