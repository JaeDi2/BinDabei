<?php
// Push-Mitteilungen (Web Push mit VAPID, RFC 8291/8292), ohne Zusatzpakete.
// Wird von api.php und erinnerung.php eingebunden. Daten liegen in daten/push.php (nicht im Repo).
declare(strict_types=1);

const PUSH_STORE = __DIR__ . '/daten/push.php';
const PUSH_LOCK  = __DIR__ . '/daten/push.lock';
const PUSH_GUARD = "<?php exit; ?>\n";
const P256_SPKI  = "3059301306072a8648ce3d020106082a8648ce3d030107034200";

function b64u(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }
function b64ud(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

/** Öffnet daten/push.php gesperrt, ruft $fn mit den Daten auf und speichert, wenn $fn true liefert. */
function pushWith(callable $fn) {
  $lock = fopen(PUSH_LOCK, 'c'); if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('push gesperrt');
  $d = is_file(PUSH_STORE) ? json_decode(substr((string)file_get_contents(PUSH_STORE), strlen(PUSH_GUARD)), true) : null;
  if (!is_array($d)) $d = [];
  $d += ['subs' => [], 'lastRun' => ''];
  if (empty($d['vapid'])) { $d['vapid'] = vapidNew(); $changed = true; }
  $r = $fn($d);
  if ($r || !empty($changed)) {
    $tmp = PUSH_STORE . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if (file_put_contents($tmp, PUSH_GUARD . json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false || !rename($tmp, PUSH_STORE)) { @unlink($tmp); throw new RuntimeException('push speichern'); }
  }
  flock($lock, LOCK_UN); fclose($lock);
  return $d;
}
function ecRaw($key): string {
  $e = openssl_pkey_get_details($key)['ec'];
  return "\x04" . str_pad($e['x'], 32, "\0", STR_PAD_LEFT) . str_pad($e['y'], 32, "\0", STR_PAD_LEFT);
}
function vapidNew(): array {
  $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
  if (!$k) throw new RuntimeException('Schlüssel');
  openssl_pkey_export($k, $pem);
  return ['pem' => $pem, 'pub' => b64u(ecRaw($k))];
}
function rawToPem(string $raw): string {
  return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(P256_SPKI) . $raw), 64, "\n") . "-----END PUBLIC KEY-----\n";
}
/** DER-Signatur (ECDSA) in das 64-Byte-Format r||s für JWT umwandeln. */
function derToRaw(string $der): string {
  $o = 2; if (ord($der[1]) & 0x80) $o += ord($der[1]) & 0x7f;
  $rl = ord($der[$o + 1]); $r = substr($der, $o + 2, $rl); $o += 2 + $rl;
  $sl = ord($der[$o + 1]); $s = substr($der, $o + 2, $sl);
  $fix = fn($x) => str_pad(ltrim($x, "\0"), 32, "\0", STR_PAD_LEFT);
  return $fix($r) . $fix($s);
}
function vapidJwt(array $vapid, string $endpoint, string $contact): string {
  $u = parse_url($endpoint); $aud = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
  $h = b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
  $c = b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => $contact], JSON_UNESCAPED_SLASHES));
  openssl_sign("$h.$c", $sig, openssl_pkey_get_private($vapid['pem']), OPENSSL_ALGO_SHA256);
  return "$h.$c." . b64u(derToRaw($sig));
}
/** Verschlüsselt den Inhalt für ein Gerät (aes128gcm, RFC 8291). */
function pushEncrypt(string $payload, string $uaPub, string $auth): string {
  $eph = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
  $asPub = ecRaw($eph);
  $secret = openssl_pkey_derive(openssl_pkey_get_public(rawToPem($uaPub)), $eph, 32);
  if ($secret === false) throw new RuntimeException('ECDH');
  $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0" . $uaPub . $asPub, $auth);
  $salt = random_bytes(16);
  $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
  $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
  $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
  return $salt . pack('N', 4096) . chr(65) . $asPub . $ct . $tag;
}
/** Schickt eine Mitteilung. Rückgabe: HTTP-Status (404/410 = Gerät abgemeldet). */
function pushSend(array $vapid, array $sub, array $msg, string $contact): int {
  $body = pushEncrypt(json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), b64ud($sub['p256dh']), b64ud($sub['auth']));
  $ch = curl_init($sub['endpoint']);
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
    CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 43200', 'Urgency: normal',
      'Authorization: vapid t=' . vapidJwt($vapid, $sub['endpoint'], $contact) . ', k=' . $vapid['pub']]]);
  curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return $code;
}
/** Erinnerung per E-Mail (Absender aus config.php). */
function reminderMail(string $from, string $to, string $body): bool {
  if (!filter_var($from, FILTER_VALIDATE_EMAIL) || !filter_var($to, FILTER_VALIDATE_EMAIL)) return false;
  $hdr = "From: Teamkabine <$from>\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
  return @mail($to, '=?UTF-8?B?' . base64_encode('Teamkabine: Bitte zu- oder absagen') . '?=', $body, $hdr);
}
function validPushSub($x): bool {
  return is_array($x) && is_string($x['endpoint'] ?? null) && preg_match('#^https://[^\s]{10,900}$#', $x['endpoint'])
    && is_string($x['p256dh'] ?? null) && strlen(b64ud($x['p256dh'])) === 65 && is_string($x['auth'] ?? null) && strlen(b64ud($x['auth'])) === 16;
}
