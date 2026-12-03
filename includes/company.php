<?php
/**
 * Coordonnées de l'entreprise — source unique pour tout le site et le Dashboard.
 *
 * Elles se modifient dans Dashboard → Paramètres → Entreprise & facturation (table company_settings) et définissent
 * les constantes utilisées partout : site public (en-tête, pied de page, Contact, pages légales, boutons WhatsApp,
 * données structurées Google), reçus, factures, courriers, e-mails.
 *
 *   GTC_NAME            raison sociale
 *   GTC_PHONE, GTC_PHONE_LINK        téléphone principal (affiché / lien « tel: »)
 *   GTC_PHONE_2, GTC_PHONE_2_LINK    téléphone secondaire
 *   GTC_WHATSAPP, GTC_WHATSAPP_DISPLAY  numéro WhatsApp (lien wa.me : chiffres seuls / affiché)
 *   GTC_EMAIL           e-mail affiché et destinataire du formulaire de contact
 *   GTC_ADDRESS, GTC_ADDRESS_SHORT   adresse de l'agence
 *   GTC_WEBSITE, GTC_NIU
 *
 * Ordre de priorité : réglage enregistré, sinon valeur par défaut des Paramètres (DEFAULT_SETTINGS), sinon secours de
 * config.php (GTC_COMPANY_DEFAULTS). Une seule requête par page ; base indisponible : valeurs de secours.
 */

require_once __DIR__ . '/db.php';

/** Coordonnées de l'entreprise (clé company_* => valeur), lues une fois par requête. */
function company_info(): array
{
    static $info = null;
    if ($info !== null) {
        return $info;
    }
    $info = GTC_COMPANY_DEFAULTS;
    foreach (DEFAULT_SETTINGS as $key => $value) {
        if (str_starts_with($key, 'company_') && trim((string) $value) !== '' && isset($info[$key])) {
            $info[$key] = trim((string) $value);
        }
    }
    try {
        $pdo = db_try();
        if ($pdo) {
            foreach ($pdo->query("SELECT setting_key, setting_value FROM company_settings WHERE setting_key LIKE 'company!_%' ESCAPE '!'") as $row) {
                $value = trim((string) $row['setting_value']);
                if ($value !== '' && isset($info[$row['setting_key']])) {
                    $info[$row['setting_key']] = $value;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('[GTC] Coordonnées de l\'entreprise : valeurs de secours (' . $e->getMessage() . ')');
    }
    return $info;
}

/**
 * Numéro au format international, chiffres seuls (« 237698881616 ») : liens tel: et wa.me.
 * Un numéro camerounais saisi sans indicatif (9 chiffres) reçoit le 237.
 */
function company_phone_digits(string $phone): string
{
    $digits = preg_replace('/\D+/', '', preg_replace('/^\s*00/', '', $phone)) ?? '';
    return strlen($digits) === 9 ? '237' . $digits : $digits;
}

(function (): void {
    $c = company_info();
    $define = static function (string $name, string $value): void {
        if (!defined($name)) {
            define($name, $value);
        }
    };
    $define('GTC_NAME', $c['company_name']);
    $define('GTC_PHONE', $c['company_phone']);
    $define('GTC_PHONE_LINK', '+' . company_phone_digits($c['company_phone']));
    $define('GTC_PHONE_2', $c['company_phone2']);
    $define('GTC_PHONE_2_LINK', '+' . company_phone_digits($c['company_phone2']));
    $define('GTC_WHATSAPP', company_phone_digits($c['company_whatsapp']));
    $define('GTC_WHATSAPP_DISPLAY', $c['company_whatsapp']);
    $define('GTC_EMAIL', $c['company_email']);
    $define('GTC_ADDRESS', $c['company_address']);
    $define('GTC_ADDRESS_SHORT', $c['company_address']);
    $define('GTC_WEBSITE', $c['company_website']);
    $define('GTC_NIU', $c['company_niu']);
})();
