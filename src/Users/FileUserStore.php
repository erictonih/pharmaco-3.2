<?php
declare(strict_types=1);
namespace Pharmaco\Users;

/** Stockage fichier JSON — développement local et tests uniquement (APP_ENV=local + USERS_FILE). Éphémère sur Vercel. */
final class FileUserStore implements UserStore
{
    public function __construct(private string $file) {}

    private function read(): array { $d = is_file($this->file) ? json_decode((string) file_get_contents($this->file), true) : []; return is_array($d) ? $d : []; }
    private function write(array $d): void { file_put_contents($this->file, json_encode(array_values($d), JSON_UNESCAPED_UNICODE), LOCK_EX); }

    public function all(): array {
        $now = gmdate('Y-m-d H:i:s'); $d = array_values(array_filter($this->read(), fn($u) => empty($u['expires_at']) || $u['expires_at'] > $now));
        if (count($d) !== count($this->read())) { $this->write($d); }
        usort($d, fn($a, $b) => strcasecmp($a['username'], $b['username'])); return array_map(fn($u) => $u + ['expires_at' => null, 'pages' => null], $d); }

    public function create(string $username, string $hash, string $role, string $createdBy, ?string $expiresAt = null, ?string $createdAt = null, ?string $pages = null): void {
        $d = $this->read();
        foreach ($d as $u) { if (strcasecmp($u['username'], $username) === 0) { throw new \RuntimeException('UNIQUE constraint failed'); } }
        $d[] = ['username' => $username, 'hash' => $hash, 'role' => $role, 'created_at' => $createdAt ?? gmdate('Y-m-d H:i:s'), 'created_by' => $createdBy, 'expires_at' => $expiresAt, 'pages' => $pages];
        $this->write($d);
    }

    public function setPages(string $username, ?string $pages): bool {
        $d = $this->read(); $hit = false;
        foreach ($d as &$u) { if (strcasecmp($u['username'], $username) === 0) { $u['pages'] = $pages; $hit = true; } }
        unset($u); if ($hit) { $this->write($d); } return $hit;
    }

    public function delete(string $username): bool {
        $d = $this->read(); $n = count($d);
        $d = array_filter($d, fn($u) => strcasecmp($u['username'], $username) !== 0);
        $this->write($d);
        return count($d) < $n;
    }

    // ── Abonnement VIP : fichiers JSON annexes (développement/tests uniquement) ──
    private function aux(string $n): array { $f = $this->file . '.' . $n; $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : []; return is_array($d) ? $d : []; }
    private function putAux(string $n, array $d): void { file_put_contents($this->file . '.' . $n, json_encode($d), LOCK_EX); }
    public function subscriptionUntil(string $username): ?string { return $this->aux('subs')[mb_strtolower($username, 'UTF-8')] ?? null; }
    public function subscriptions(): array { return $this->aux('subs'); }
    public function submitPayment(string $id, string $username, int $amount, string $currency, int $days, string $reference, string $sender): void {
        $p = $this->aux('pay'); foreach ($p as $x) { if ($x['reference'] === $reference) { throw new \RuntimeException('UNIQUE constraint failed'); } }
        $p[$id] = ['id' => $id, 'username' => mb_strtolower($username, 'UTF-8'), 'amount' => $amount, 'currency' => $currency, 'days' => $days, 'status' => 'submitted', 'reference' => $reference, 'sender' => $sender,
                   'created_at' => gmdate('Y-m-d H:i:s'), 'decided_by' => '', 'decided_at' => '', 'note' => '']; $this->putAux('pay', $p);
    }
    public function payment(string $id): ?array { return $this->aux('pay')[$id] ?? null; }
    public function payments(?string $status = null, ?string $username = null, int $limit = 50): array {
        $l = array_values(array_filter($this->aux('pay'), fn($x) => ($status === null || $x['status'] === $status) && ($username === null || $x['username'] === mb_strtolower($username, 'UTF-8'))));
        usort($l, fn($a, $b) => strcmp($b['created_at'], $a['created_at'])); return array_slice($l, 0, $limit);
    }
    public function decidePayment(string $id, bool $accept, string $by, string $note): ?string {
        $p = $this->aux('pay'); if (($p[$id]['status'] ?? '') !== 'submitted') { return null; }
        $now = gmdate('Y-m-d H:i:s'); $p[$id] = ['status' => $accept ? 'confirmed' : 'rejected', 'decided_by' => $by, 'decided_at' => $now, 'note' => $note] + $p[$id]; $this->putAux('pay', $p);
        if (!$accept) { return ''; }
        $s = $this->aux('subs'); $u = $p[$id]['username']; $cur = $s[$u] ?? null; $base = ($cur && $cur > $now) ? $cur : $now;
        $s[$u] = (new \DateTimeImmutable($base, new \DateTimeZone('UTC')))->modify('+' . $p[$id]['days'] . ' days')->format('Y-m-d H:i:s'); $this->putAux('subs', $s);
        return $s[$u];
    }

    public function setSubscriptionMax(string $usernameLc, string $until): void { $s = $this->aux('subs'); if (($s[$usernameLc] ?? '') < $until) { $s[$usernameLc] = $until; $this->putAux('subs', $s); } }
    public function restorePayment(array $p): bool {
        $a = $this->aux('pay'); foreach ($a as $x) { if ($x['id'] === $p['id'] || ($p['reference'] !== '' && $x['reference'] === $p['reference'])) { return false; } }
        $a[$p['id']] = $p; $this->putAux('pay', $a); return true;
    }
    public function saveSnapshot(string $json, string $by, int $users, int $payments, int $keep = 14): void {
        $a = $this->aux('snap'); $id = (string) (count($a) ? max(array_map('intval', array_keys($a))) + 1 : 1);
        $a[$id] = ['id' => $id, 'created_at' => gmdate('Y-m-d H:i:s'), 'created_by' => $by, 'users' => $users, 'payments' => $payments, 'data' => $json];
        while (count($a) > $keep) { unset($a[array_key_first($a)]); } $this->putAux('snap', $a);
    }
    public function snapshots(): array { $a = array_reverse($this->aux('snap')); return array_values(array_map(fn($x) => array_diff_key($x, ['data' => 1]), $a)); }
    public function snapshot(string $id): ?string { return $this->aux('snap')[$id]['data'] ?? null; }

    public function health(): array {
        $t = microtime(true); $probe = $this->file . '.probe'; $v = bin2hex(random_bytes(4));
        $ok = @file_put_contents($probe, $v) !== false && @file_get_contents($probe) === $v; @unlink($probe);
        return ['backend' => 'Fichier local (développement)', 'host' => basename($this->file), 'users' => count($this->read()), 'roundtrip' => $ok, 'ms' => (int) round((microtime(true) - $t) * 1000)];
    }
}
