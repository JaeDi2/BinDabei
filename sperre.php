<?php
// Gemeinsame Versuchssperre für den Notfallcode und die Verwaltungs-Anmeldung (api.php und inventory-api.php).
// Gesperrt wird nur der Absender (Internetanschluss), nicht der Zugang selbst: Fremde können die Leitung so nicht aussperren.
// Gespeichert wird keine IP-Adresse, nur ein nicht umkehrbarer Schlüssel daraus, und nur bis zu 1 Stunde.
declare(strict_types=1);
const SPERRE_FILE = __DIR__ . '/daten/sperre.php';
const SPERRE_MAX = 10;        // Fehlversuche je Absender ...
const SPERRE_FENSTER = 900;   // ... innerhalb von 15 Minuten
const SPERRE_DAUER = 900;     // dann 15 Minuten gesperrt

function sperreKey(string $pepper): string { return substr(hash_hmac('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''), $pepper . '|sperre'), 0, 24); }
function sperreDo(callable $fn) {
  $h = @fopen(SPERRE_FILE, 'c+'); if (!$h) return $fn([])[1] ?? 0;
  flock($h, LOCK_EX);
  $raw = stream_get_contents($h); $d = json_decode(substr((string)$raw, 15), true); if (!is_array($d)) $d = [];
  $now = time(); foreach ($d as $k => $x) if (($x['until'] ?? 0) < $now && ($x['first'] ?? 0) < $now - 3600) unset($d[$k]);
  [$d, $ret] = $fn($d);
  ftruncate($h, 0); rewind($h); fwrite($h, "<?php exit; ?>\n" . json_encode($d)); fflush($h);
  flock($h, LOCK_UN); fclose($h);
  return $ret;
}
/** Sekunden, die dieser Absender noch gesperrt ist (0 = frei). */
function sperreRest(string $pepper): int {
  $k = sperreKey($pepper);
  return sperreDo(fn($d) => [$d, max(0, ($d[$k]['until'] ?? 0) - time())]);
}
function sperreFehler(string $pepper): void {
  $k = sperreKey($pepper);
  sperreDo(function ($d) use ($k) {
    $now = time(); $x = $d[$k] ?? ['n' => 0, 'first' => $now, 'until' => 0];
    if ($x['first'] < $now - SPERRE_FENSTER) $x = ['n' => 0, 'first' => $now, 'until' => 0];
    $x['n']++; if ($x['n'] >= SPERRE_MAX) { $x['until'] = $now + SPERRE_DAUER; $x['n'] = 0; $x['first'] = $now; }
    $d[$k] = $x; return [$d, 0];
  });
}
function sperreMeldung(int $rest): string { return 'Zu viele Fehlversuche von diesem Anschluss. Bitte in ' . max(1, (int)ceil($rest / 60)) . ' Minuten erneut versuchen.'; }
