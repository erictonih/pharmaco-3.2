<?php
declare(strict_types=1);
namespace Pharmaco\Auth;

/**
 * Catalogue des pages attribuables aux utilisateurs (cases à cocher dans la gestion des utilisateurs).
 * Le tableau de bord (accueil) est toujours accessible ; les pages d'administration restent réservées au Super Admin.
 * « premium » = module payant : accessible par abonnement actif, ou si le Super Admin l'a explicitement attribué.
 * Stockage : liste séparée par des virgules (« situation,carte ») ; NULL = accès par défaut du rôle ; « » = aucune page en plus de l'accueil.
 */
final class Pages
{
    public const CATALOG = [
        'situation' => ['Analyse épidémiologique', false],
        'carte'     => ['Carte des districts', false],
        'symptomes' => ['Symptômes & profil clinique', false],
        'statistiques' => ['Résultats statistiques (OR, p-value)', false],
        'previsions' => ['Prévisions & machine learning', false],
        'alertes'   => ['Alertes & qualité des données', false],
        'rapport'   => ['Point de situation (PDF / PPT)', true],
        'sitrep'    => ['SitRep hebdo (PDF / Word)', true],
    ];

    public static function isPremium(string $p): bool { return self::CATALOG[$p][1] ?? false; }
    public static function defaults(): array { return array_keys(array_filter(self::CATALOG, fn($c) => !$c[1])); }

    /** Pages cochées dans un formulaire → liste valide, ordonnée selon le catalogue. */
    public static function fromInput($v): array {
        $v = is_array($v) ? array_map('strval', $v) : [];
        return array_values(array_filter(array_keys(self::CATALOG), fn($k) => in_array($k, $v, true)));
    }
    public static function serialize(array $pages): string { return implode(',', self::fromInput($pages)); }
    /** @return ?list<string> null = défaut du rôle */
    public static function parse(?string $s): ?array {
        if ($s === null) { return null; }
        return $s === '' ? [] : self::fromInput(explode(',', $s));
    }
    /** Valide une valeur stockée (restauration de sauvegarde) : null ou liste de clés connues. */
    public static function validStored($s): bool {
        if ($s === null) { return true; }
        if (!is_string($s)) { return false; }
        foreach ($s === '' ? [] : explode(',', $s) as $k) { if (!isset(self::CATALOG[$k])) { return false; } }
        return true;
    }
}
