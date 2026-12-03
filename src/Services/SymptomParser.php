<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Extraction des signes cliniques depuis le TEXTE LIBRE du Sheet, à l'aide du dictionnaire config/symptom_catalog.json.
 * Règles : texte normalisé (minuscules, sans accents) ; découpé en clauses (virgule, point, point-virgule, « et », « avec »…) ;
 * un signe est NIÉ si un marqueur de négation précède le mot-clé dans la même clause (« pas de fièvre », « sans prurit »).
 * « Non mentionné » n'est JAMAIS « absent » : seules les négations explicites donnent « absent ».
 */
final class SymptomParser
{
    private array $symptoms; private array $negations; private array $noInfo; private array $re = []; private string $negRe;

    public function __construct(?array $catalog = null) {
        $catalog ??= json_decode((string) file_get_contents(__DIR__ . '/../../config/symptom_catalog.json'), true);
        $this->symptoms = $catalog['symptoms']; $this->negations = $catalog['negations'];
        $this->noInfo = array_map([self::class, 'norm'], $catalog['no_info_values']);
        foreach ($this->symptoms as $s) {
            $this->re[$s['id']] = $this->compile($s['kw']);
            if (!empty($s['neg_kw'])) { $this->re[$s['id'] . '#neg'] = $this->compile($s['neg_kw']); }
        }
        $this->negRe = '/(?<![a-z])(' . implode('|', array_map(static fn($n) => preg_quote(trim(self::norm($n)), '/'), $this->negations)) . ')(?![a-z])/u';
    }

    public function catalog(): array { return $this->symptoms; }

    public static function norm(string $s): string {
        $s = mb_strtolower($s, 'UTF-8');
        $s = strtr($s, ['à'=>'a','â'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','î'=>'i','ï'=>'i','ô'=>'o','ö'=>'o','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','œ'=>'oe','’'=>"'",'`'=>"'"]);
        return trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    }

    /** Début de mot obligatoire ; mots courts (≤ 4 lettres) : fin de mot (pluriel s/x toléré) pour éviter « main » dans « maintenant ». */
    private function compile(array $kws): string {
        $p = [];
        foreach ($kws as $k) {
            $k = trim(self::norm($k)); $q = preg_quote($k, '/');
            $p[] = strlen($k) <= 4 ? $q . '(?:s|x)?(?![a-z])' : $q;
        }
        return '/(?<![a-z])(?:' . implode('|', $p) . ')/u';
    }

    public function hasInfo(string $raw): bool { return !in_array(self::norm($raw), $this->noInfo, true); }

    /** @return array{has_text:bool,present:string[],absent:string[]} */
    public function parse(string $raw): array {
        if (!$this->hasInfo($raw)) { return ['has_text' => false, 'present' => [], 'absent' => []]; }
        $present = []; $absent = [];
        $clauses = preg_split('/[,;.\n\/()]+|\bet\b|\bavec\b|\bmais\b|\bpuis\b/u', self::norm($raw)) ?: [];
        foreach ($clauses as $c) {
            $c = trim($c); if ($c === '') { continue; }
            $negPos = preg_match($this->negRe, $c, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : null;
            foreach ($this->symptoms as $s) {
                $id = $s['id'];
                if (isset($this->re[$id . '#neg']) && preg_match($this->re[$id . '#neg'], $c)) { $absent[$id] = true; continue; }
                if (preg_match($this->re[$id], $c, $mm, PREG_OFFSET_CAPTURE)) {
                    if ($negPos !== null && $negPos < $mm[0][1]) { $absent[$id] = true; } else { $present[$id] = true; }
                }
            }
        }
        foreach ($present as $id => $_) { unset($absent[$id]); }   // une mention positive l'emporte sur une négation d'une autre clause
        return ['has_text' => true, 'present' => array_keys($present), 'absent' => array_keys($absent)];
    }
}
