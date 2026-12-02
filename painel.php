<?php
/*
 * Anvora AI · Painel de clientes e cobranças
 * Um arquivo só, na pasta public_html. Pode ter qualquer nome.
 * Os dados ficam fora da pasta pública (domains/anvoraai.com/anvora-admin-dados).
 * Notificações: a tarefa agendada (cron) roda "php <este arquivo> cron" de hora em hora.
 */
declare(strict_types=1);
date_default_timezone_set('America/Sao_Paulo');

/* Código de instalação: só quem tem este código cria a primeira senha. */
const CODIGO_INSTALACAO = 'TROQUE-ESTE-CODIGO';   // defina um código só seu antes de publicar
const SITE_URL = 'https://anvoraai.com';
const HORA_NOTIFICACAO = 8;   // a partir de que hora o resumo do dia é enviado

const GUARD = "<?php http_response_code(404); exit; ?>\n";

/* ---------- Armazenamento ---------- */
function data_dir(): string {
    static $dir = null;
    if ($dir !== null) return $dir;
    $out = dirname(__DIR__) . '/anvora-admin-dados';
    if (is_dir($out) || @mkdir($out, 0750, true)) {
        if (is_writable($out)) return $dir = $out;
    }
    $in = __DIR__ . '/anvora-dados';
    if (!is_dir($in)) mkdir($in, 0750, true);
    if (!is_file($in . '/.htaccess')) file_put_contents($in . '/.htaccess', "Require all denied\nDeny from all\n");
    if (!is_file($in . '/index.html')) file_put_contents($in . '/index.html', '');
    return $dir = $in;
}

function default_config(): array {
    return [
        'senha_hash'  => '',
        'pix'         => '',
        'pix_nome'    => '',
        'pix_banco'   => '',
        'assinatura'  => 'Vitor · Anvora AI',
        'aviso_dias'  => 3,
        'tpl_aviso'   => "Olá, {nome}! Tudo bem?\n\nPassando para lembrar que a {descricao} do site da {negocio}, no valor de {valor}, vence em {vencimento}, {prazo}.\n\n{pagamento}\n\nSe já tiver pago, é só desconsiderar esta mensagem. Obrigado!",
        'tpl_hoje'    => "Olá, {nome}! Tudo bem?\n\nHoje, {vencimento}, vence a {descricao} do site da {negocio}.\n\nValor: {valor}\n\n{pagamento}\n\nAssim que pagar, me envie o comprovante por aqui, por favor. Qualquer dúvida, estou à disposição!",
        'tpl_atraso'  => "Olá, {nome}! Tudo bem?\n\nA {descricao} do site da {negocio}, no valor de {valor}, venceu em {vencimento} e ainda consta em aberto aqui. Consegue verificar pra mim?\n\n{pagamento}\n\nSe já pagou, me envie o comprovante, por favor. Obrigado!",
    ];
}
function default_db(): array { return ['config' => default_config(), 'clientes' => [], 'pagamentos' => [], 'lembretes' => [], 'push' => [], 'ultimo_envio' => '']; }

function file_tx(string $name, callable $default, ?callable $fn = null): array {
    $path = data_dir() . '/' . $name;
    $fh = fopen($path, 'c+');
    if (!$fh) { http_response_code(500); exit('Não foi possível abrir os dados.'); }
    flock($fh, $fn ? LOCK_EX : LOCK_SH);
    $raw = stream_get_contents($fh);
    $d = ($raw && str_starts_with($raw, GUARD)) ? json_decode(substr($raw, strlen(GUARD)), true) : null;
    if (!is_array($d)) { $d = $default(); if (!$fn) { flock($fh, LOCK_EX); $fn = function (&$x) {}; } }
    if ($fn) {
        $fn($d);
        ftruncate($fh, 0); rewind($fh);
        fwrite($fh, GUARD . json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        fflush($fh);
    }
    flock($fh, LOCK_UN); fclose($fh);
    return $d;
}

function db_normalize(array &$db): void {
    $cfg = $db['config'] ?? [];
    if (!array_key_exists('tpl_aviso', $cfg)) $cfg['aviso_dias'] = 3;          // vindo da versão anterior
    $db['config'] = array_merge(default_config(), $cfg);
    foreach (['clientes', 'pagamentos', 'lembretes', 'push'] as $k) $db[$k] = $db[$k] ?? [];
    $db['ultimo_envio'] = $db['ultimo_envio'] ?? '';
    foreach ($db['pagamentos'] as &$p) { if (!isset($p['tipo'])) { $p['tipo'] = 'm'; $p['ref'] = $p['mes'] ?? ''; } }
    unset($p);
}
function db_tx(?callable $fn = null): array {
    $wrap = $fn ? function (&$d) use ($fn) { db_normalize($d); $fn($d); } : null;
    $db = file_tx('banco.php', 'default_db', $wrap);
    db_normalize($db);
    return $db;
}

/* ---------- Limite de tentativas ---------- */
function client_key(): string { return substr(hash('sha256', 'anv|' . ($_SERVER['REMOTE_ADDR'] ?? '0')), 0, 20); }
function rate(string $bucket, int $limit, int $window, bool $record): bool {
    $ok = true;
    file_tx('limites.php', fn() => [], function (&$all) use ($bucket, $limit, $window, $record, &$ok) {
        $now = time();
        foreach ($all as $k => $list) {
            $all[$k] = array_values(array_filter((array)$list, fn($t) => is_int($t) && $t > $now - 86400));
            if (!$all[$k]) unset($all[$k]);
        }
        $ok = count(array_filter($all[$bucket] ?? [], fn($t) => $t > $now - $window)) < $limit;
        if ($record) $all[$bucket][] = $now;
    });
    return $ok;
}
function rate_clear(string $bucket): void { file_tx('limites.php', fn() => [], function (&$all) use ($bucket) { unset($all[$bucket]); }); }

/* ---------- Utilidades ---------- */
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function brl($v): string { return 'R$ ' . number_format((float)$v, 2, ',', '.'); }
function uid(): string { return bin2hex(random_bytes(6)); }
function valid_date(string $d): bool { $x = DateTime::createFromFormat('!Y-m-d', $d); return $x && $x->format('Y-m-d') === $d; }
function valid_ym(string $m): bool { return (bool)preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m); }
function fdate(string $d): string { return date('d/m/Y', strtotime($d)); }
function fdm(string $d): string { return date('d/m', strtotime($d)); }
const MESES = ['', 'jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
const MESES_EXT = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
function fym(string $ym): string { [$y, $m] = explode('-', $ym); return MESES[(int)$m] . '/' . $y; }
function ym_add(string $ym, int $n): string { $d = new DateTime($ym . '-01'); $d->modify(($n >= 0 ? '+' : '') . $n . ' month'); return $d->format('Y-m'); }
function date_add_months(string $d, int $n): string {
    $ym = ym_add(substr($d, 0, 7), $n);
    $last = (int)date('t', strtotime($ym . '-01'));
    return $ym . '-' . sprintf('%02d', min((int)substr($d, 8, 2), $last));
}
function days_between(string $a, string $b): int { return (int)round((strtotime($b) - strtotime($a)) / 86400); }
function money_in(string $v): float { $v = str_replace(['R$', ' '], '', $v); if (str_contains($v, ',')) $v = str_replace(['.', ','], ['', '.'], $v); return max(0, round((float)$v, 2)); }
function phone_wa(string $tel): string { $t = preg_replace('/\D/', '', $tel); if ($t !== '' && strlen($t) <= 11) $t = '55' . $t; return $t; }
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_dec(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

function due_month(array $c, string $ym): string {
    $last = (int)date('t', strtotime($ym . '-01'));
    return $ym . '-' . sprintf('%02d', min(max(1, (int)$c['dia']), $last));
}
function contract_months(array $c, string $today): array {
    if (!valid_ym((string)($c['inicio'] ?? '')) || (float)($c['valor'] ?? 0) <= 0) return [];
    $n = (int)($c['meses'] ?? 0);
    $out = [];
    if ($n <= 0) {
        $m = $c['inicio']; $lim = ym_add(substr($today, 0, 7), 1);
        while ($m <= $lim && count($out) < 120) { $out[] = $m; $m = ym_add($m, 1); }
        return $out;
    }
    for ($i = 0; $i < $n; $i++) $out[] = ym_add($c['inicio'], $i);
    return $out;
}

/** Todas as cobranças de um cliente: parcelas da criação e mensalidades. */
function client_charges(array $c, string $today): array {
    $out = [];
    $vc = (float)($c['criacao_valor'] ?? 0); $np = max(1, min(12, (int)($c['criacao_parcelas'] ?? 1))); $d1 = (string)($c['criacao_venc'] ?? '');
    if ($vc > 0 && valid_date($d1)) {
        $base = floor($vc * 100 / $np) / 100;
        for ($i = 1; $i <= $np; $i++) {
            $out[] = [
                'tipo' => 'c', 'ref' => (string)$i,
                'label' => $np > 1 ? "Criação · parcela $i de $np" : 'Criação do site',
                'desc' => $np > 1 ? "parcela $i de $np da criação" : 'criação',
                'valor' => $i < $np ? $base : round($vc - $base * ($np - 1), 2),
                'due' => date_add_months($d1, $i - 1),
            ];
        }
    }
    foreach (contract_months($c, $today) as $m) {
        $out[] = [
            'tipo' => 'm', 'ref' => $m,
            'label' => 'Mensalidade ' . fym($m),
            'desc' => 'mensalidade de ' . MESES_EXT[(int)substr($m, 5, 2)],
            'valor' => (float)$c['valor'],
            'due' => due_month($c, $m),
        ];
    }
    return $out;
}
function paid_map(array $db): array { $m = []; foreach ($db['pagamentos'] as $p) $m[$p['cliente_id'] . '|' . $p['tipo'] . '|' . $p['ref']] = $p; return $m; }

/* ---------- Mensagens de WhatsApp ---------- */
function pix_block(array $cfg): string {
    if (trim((string)$cfg['pix']) === '') return '';
    $t = "Para pagar via Pix:\nChave: " . trim((string)$cfg['pix']);
    if (trim((string)$cfg['pix_nome']) !== '') $t .= "\nFavorecido: " . trim((string)$cfg['pix_nome']);
    if (trim((string)$cfg['pix_banco']) !== '') $t .= "\nBanco: " . trim((string)$cfg['pix_banco']);
    return $t;
}
function wa_message(array $cfg, string $tipo, array $c, array $ch, string $today): string {
    $tpl = (string)$cfg[$tipo === 'atraso' ? 'tpl_atraso' : ($tipo === 'hoje' ? 'tpl_hoje' : 'tpl_aviso')];
    $diff = days_between($today, $ch['due']);
    if ($diff <= 0) $diff = (int)$cfg['aviso_dias'];
    $msg = strtr($tpl, [
        '{nome}' => explode(' ', trim((string)$c['nome']))[0] ?: (string)$c['nome'],
        '{negocio}' => (string)($c['negocio'] ?: $c['nome']),
        '{descricao}' => $ch['desc'],
        '{valor}' => brl($ch['valor']),
        '{vencimento}' => fdate($ch['due']),
        '{prazo}' => $diff === 1 ? 'amanhã' : "daqui a $diff dias",
        '{pagamento}' => pix_block($cfg),
    ]);
    if (trim((string)$cfg['assinatura']) !== '') $msg .= "\n\n" . trim((string)$cfg['assinatura']);
    return trim(preg_replace("/\n{3,}/", "\n\n", $msg));
}
function wa_link(array $cfg, string $tipo, array $c, array $ch, string $today): string {
    return 'https://wa.me/' . phone_wa((string)$c['tel']) . '?text=' . rawurlencode(wa_message($cfg, $tipo, $c, $ch, $today));
}

/* ---------- Agenda do dia (painel e notificação) ---------- */
function agenda(array $db, string $today): array {
    $paid = paid_map($db);
    $aviso = (int)$db['config']['aviso_dias'];
    $lim = date('Y-m-d', strtotime($today . " +$aviso days"));
    $r = ['atraso' => [], 'hoje' => [], 'proximas' => [], 'previsto' => 0.0];
    $curYM = substr($today, 0, 7);
    foreach ($db['clientes'] as $c) {
        if (($c['status'] ?? 'ativo') !== 'ativo') continue;
        foreach (client_charges($c, $today) as $ch) {
            if (substr($ch['due'], 0, 7) === $curYM) $r['previsto'] += $ch['valor'];
            if (isset($paid[$c['id'] . '|' . $ch['tipo'] . '|' . $ch['ref']])) continue;
            $it = ['c' => $c, 'ch' => $ch];
            if ($ch['due'] < $today) $r['atraso'][] = $it;
            elseif ($ch['due'] === $today) $r['hoje'][] = $it;
            elseif ($ch['due'] <= $lim) $r['proximas'][] = $it;
        }
    }
    foreach (['atraso', 'hoje', 'proximas'] as $k) usort($r[$k], fn($x, $y) => strcmp($x['ch']['due'], $y['ch']['due']));
    return $r;
}

function summary_today(array $db, string $today): ?array {
    $a = agenda($db, $today);
    $aviso = (int)$db['config']['aviso_dias'];
    $dia = date('Y-m-d', strtotime($today . " +$aviso days"));
    $lines = [];
    foreach ($a['hoje'] as $it) $lines[] = 'Vence hoje: ' . $it['c']['nome'] . ' · ' . brl($it['ch']['valor']);
    foreach ($a['proximas'] as $it) if ($it['ch']['due'] === $dia) $lines[] = "Mandar aviso de $aviso dias: " . $it['c']['nome'] . ' · ' . brl($it['ch']['valor']);
    if ($a['atraso']) $lines[] = count($a['atraso']) . (count($a['atraso']) === 1 ? ' cobrança em atraso' : ' cobranças em atraso');
    foreach ($db['lembretes'] as $l) if (empty($l['feito']) && $l['data'] === $today) $lines[] = 'Lembrete: ' . $l['texto'];
    if (!$lines) return null;
    $body = implode("\n", array_slice($lines, 0, 5));
    if (count($lines) > 5) $body .= "\n+ " . (count($lines) - 5) . ' itens';
    return ['title' => 'Cobranças de hoje · Anvora', 'body' => $body];
}

/* ---------- Notificações (Web Push com chaves VAPID) ---------- */
function vapid_keys(): array {
    return file_tx('vapid.php', function () {
        $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        openssl_pkey_export($k, $pem);
        $d = openssl_pkey_get_details($k);
        $pub = "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
        return ['priv' => $pem, 'pub' => b64u($pub)];
    });
}
function der_to_raw(string $der): string {
    $o = 2; $out = '';
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$o + 1]);
        $v = ltrim(substr($der, $o + 2, $len), "\0");
        $out .= str_pad($v, 32, "\0", STR_PAD_LEFT);
        $o += 2 + $len;
    }
    return $out;
}
function p256_pub_pem(string $raw): string {
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}
/** Monta a requisição de push: cabeçalho de autorização e corpo criptografado (RFC 8291). */
function push_build(array $sub, string $payload, array $vapid): array {
    $endpoint = (string)$sub['endpoint'];
    $p = parse_url($endpoint);
    $aud = $p['scheme'] . '://' . $p['host'];
    $jh = b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $jc = b64u(json_encode(['aud' => $aud, 'exp' => time() + 43200, 'sub' => SITE_URL]));
    openssl_sign("$jh.$jc", $der, $vapid['priv'], OPENSSL_ALGO_SHA256);
    $jwt = "$jh.$jc." . b64u(der_to_raw($der));

    $uaPub = b64u_dec((string)$sub['keys']['p256dh']);
    $auth = b64u_dec((string)$sub['keys']['auth']);
    $eph = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $ed = openssl_pkey_get_details($eph);
    $asPub = "\x04" . str_pad($ed['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ed['ec']['y'], 32, "\0", STR_PAD_LEFT);
    $shared = strlen($uaPub) === 65 ? @openssl_pkey_derive(p256_pub_pem($uaPub), $eph, 32) : false;
    if (!is_string($shared) || strlen($shared) !== 32) throw new RuntimeException('Inscrição inválida');
    $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPub . $asPub, $auth);
    $salt = random_bytes(16);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    $body = $salt . pack('N', 4096) . chr(65) . $asPub . $ct . $tag;
    return ['endpoint' => $endpoint, 'auth' => 'vapid t=' . $jwt . ', k=' . $vapid['pub'], 'body' => $body];
}
function push_send(array $sub, array $msg, array $vapid): int {
    $r = push_build($sub, json_encode($msg, JSON_UNESCAPED_UNICODE), $vapid);
    $ch = curl_init($r['endpoint']);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $r['body'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ['Authorization: ' . $r['auth'], 'Content-Encoding: aes128gcm', 'Content-Type: application/octet-stream', 'TTL: 43200', 'Urgency: high'],
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code;
}
/** Envia para todos os aparelhos e remove os que não existem mais. */
function push_all(array $msg): array {
    $db = db_tx(); $vapid = vapid_keys(); $ok = 0; $dead = [];
    foreach ($db['push'] as $s) {
        try { $code = push_send($s, $msg, $vapid); } catch (Throwable $e) { $code = 410; }
        if ($code >= 200 && $code < 300) $ok++;
        elseif (in_array($code, [404, 410], true)) $dead[] = $s['endpoint'];
    }
    if ($dead) db_tx(function (&$d) use ($dead) { $d['push'] = array_values(array_filter($d['push'], fn($s) => !in_array($s['endpoint'], $dead, true))); });
    return ['ok' => $ok, 'total' => count($db['push'])];
}

/* ---------- Modo tarefa agendada (linha de comando) ---------- */
if (PHP_SAPI === 'cli') {
    $cmd = $argv[1] ?? '';
    $today = date('Y-m-d');
    if ($cmd === 'cron' || $cmd === 'cron-agora') {
        $db = db_tx();
        if ($cmd === 'cron' && ((int)date('G') < HORA_NOTIFICACAO || $db['ultimo_envio'] === $today)) exit(0);
        db_tx(function (&$d) use ($today) { $d['ultimo_envio'] = $today; });
        $s = summary_today($db, $today);
        if ($s && $db['push']) push_all($s + ['url' => basename(__FILE__) . '?p=painel']);
        exit(0);
    }
    if ($cmd === 'pushtest') {   // uso interno de teste: php arquivo pushtest '<inscrição json>' '<texto>'
        $r = push_build(json_decode($argv[2], true), $argv[3] ?? 'teste', vapid_keys());
        echo json_encode(['auth' => $r['auth'], 'body' => base64_encode($r['body']), 'pub' => vapid_keys()['pub']]);
        exit(0);
    }
    exit(0);
}

/* ---------- Arquivos do app (manifesto e service worker) ---------- */
$self = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'painel.php'));
if (isset($_GET['manifest'])) {
    header('Content-Type: application/manifest+json; charset=utf-8');
    echo json_encode([
        'name' => 'Painel Anvora AI', 'short_name' => 'Painel Anvora', 'start_url' => $self . '?p=painel', 'scope' => './',
        'display' => 'standalone', 'background_color' => '#070B16', 'theme_color' => '#03050C',
        'icons' => [['src' => '/apple-touch-icon.png', 'sizes' => '180x180', 'type' => 'image/png'], ['src' => '/favicon.png', 'sizes' => '64x64', 'type' => 'image/png']],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if (isset($_GET['sw'])) {
    header('Content-Type: application/javascript; charset=utf-8');
    header('Cache-Control: no-cache');
    echo <<<'JS'
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', e => e.waitUntil(self.clients.claim()));
self.addEventListener('push', e => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch (_) { d = { body: e.data ? e.data.text() : '' }; }
  e.waitUntil(self.registration.showNotification(d.title || 'Painel Anvora', {
    body: d.body || 'Você tem cobranças para hoje.', icon: '/apple-touch-icon.png', badge: '/favicon.png',
    tag: 'anvora-cobrancas', renotify: true, data: { url: d.url || './' }
  }));
});
self.addEventListener('notificationclick', e => {
  e.notification.close();
  const url = new URL(e.notification.data.url || './', self.registration.scope).href;
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
    for (const w of list) { if ('focus' in w) { w.navigate(url); return w.focus(); } }
    return self.clients.openWindow(url);
  }));
});
JS;
    exit;
}

/* ---------- Sessão e cabeçalhos ---------- */
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_name('anvora_admin');
session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 30, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => $secure]);
ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 30));
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$csrf = $_SESSION['csrf'];
if (!empty($_SESSION['ok']) && time() - (int)($_SESSION['seen'] ?? 0) > 30 * 86400) { $_SESSION = []; session_regenerate_id(true); $_SESSION['csrf'] = $csrf; }
if (!empty($_SESSION['ok'])) $_SESSION['seen'] = time();

$db = db_tx();
$cfg = $db['config'];
$page = (string)($_GET['p'] ?? 'painel');
$flash = $_SESSION['flash'] ?? ''; unset($_SESSION['flash']);
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$today = date('Y-m-d');
$curYM = substr($today, 0, 7);

function go(string $q, string $msg = ''): never { if ($msg) $_SESSION['flash'] = $msg; header('Location: ?' . $q); exit; }
function check_csrf(): void { if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Sessão expirada. Volte e tente de novo.'); } }
function csrf_field(): string { global $csrf; return '<input type="hidden" name="csrf" value="' . h($csrf) . '">'; }
function safe_back(string $b): string { return preg_match('/^p=[a-z]+(&id=[a-f0-9]+)?$/', $b) ? $b : 'p=painel'; }

/* ---------- Primeiro acesso ---------- */
if ($cfg['senha_hash'] === '') {
    $err = '';
    if ($post) {
        check_csrf();
        if (!rate('setup:' . client_key(), 5, 900, true)) $err = 'Muitas tentativas. Espere 15 minutos.';
        else {
            $s1 = (string)($_POST['s1'] ?? ''); $s2 = (string)($_POST['s2'] ?? '');
            if (CODIGO_INSTALACAO === '' || !hash_equals(CODIGO_INSTALACAO, trim((string)($_POST['codigo'] ?? '')))) $err = 'Código de instalação incorreto.';
            elseif (strlen($s1) < 10) $err = 'A senha precisa ter pelo menos 10 caracteres.';
            elseif ($s1 !== $s2) $err = 'As senhas não conferem.';
            else {
                db_tx(function (&$d) use ($s1) { if (($d['config']['senha_hash'] ?? '') === '') $d['config']['senha_hash'] = password_hash($s1, PASSWORD_DEFAULT); });
                rate_clear('setup:' . client_key());
                session_regenerate_id(true); $_SESSION['ok'] = true; $_SESSION['seen'] = time();
                go('p=painel', 'Senha criada. Bem-vindo ao painel!');
            }
        }
    }
    auth_page('Criar senha do painel', 'Primeiro acesso: informe o código de instalação e crie a sua senha.', $err, true);
}

/* ---------- Login ---------- */
if ($page === 'sair') { $_SESSION = []; session_destroy(); header('Location: ' . $self); exit; }
if (empty($_SESSION['ok'])) {
    $err = '';
    if ($post) {
        check_csrf();
        $k = 'login:' . client_key();
        if (!rate($k, 5, 900, false) || !rate('login:all', 40, 900, false)) $err = 'Muitas tentativas. Espere 15 minutos.';
        elseif (password_verify((string)($_POST['senha'] ?? ''), $cfg['senha_hash'])) {
            rate_clear($k); session_regenerate_id(true); $_SESSION['ok'] = true; $_SESSION['seen'] = time(); go('p=painel');
        } else { rate($k, 1000, 900, true); rate('login:all', 1000, 900, true); $err = 'Senha incorreta.'; }
    }
    auth_page('Painel Anvora AI', 'Entre com a sua senha.', $err, false);
}

/* ---------- Ações ---------- */
if ($post) {
    check_csrf();
    $a = (string)($_POST['a'] ?? '');

    if ($a === 'push_sub' || $a === 'push_teste' || $a === 'push_sair') {
        header('Content-Type: application/json; charset=utf-8');
        if ($a === 'push_sub') {
            $raw = isset($_POST['sub64']) ? b64u_dec((string)$_POST['sub64']) : (string)($_POST['sub'] ?? '');
            $s = json_decode($raw, true);
            if (!is_array($s) || !preg_match('#^https://#', (string)($s['endpoint'] ?? '')) || empty($s['keys']['p256dh']) || empty($s['keys']['auth'])) { echo '{"ok":false}'; exit; }
            $s = ['endpoint' => (string)$s['endpoint'], 'keys' => ['p256dh' => (string)$s['keys']['p256dh'], 'auth' => (string)$s['keys']['auth']],
                  'nome' => mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'Aparelho'), 0, 80), 'criado' => date('Y-m-d H:i')];
            db_tx(function (&$d) use ($s) { $d['push'] = array_values(array_filter($d['push'], fn($x) => $x['endpoint'] !== $s['endpoint'])); $d['push'][] = $s; });
            echo '{"ok":true}'; exit;
        }
        if ($a === 'push_sair') {
            $ep = (string)($_POST['endpoint'] ?? '');
            db_tx(function (&$d) use ($ep) { $d['push'] = array_values(array_filter($d['push'], fn($x) => $x['endpoint'] !== $ep)); });
            echo '{"ok":true}'; exit;
        }
        $s = summary_today($db, $today) ?? ['title' => 'Painel Anvora', 'body' => 'As notificações estão funcionando. Nada vence hoje.'];
        echo json_encode(push_all($s + ['url' => $self . '?p=painel'])); exit;
    }

    if ($a === 'cliente_salvar') {
        $id = (string)($_POST['id'] ?? '');
        $c = [
            'nome'    => trim(mb_substr((string)($_POST['nome'] ?? ''), 0, 80)),
            'negocio' => trim(mb_substr((string)($_POST['negocio'] ?? ''), 0, 80)),
            'tel'     => preg_replace('/\D/', '', (string)($_POST['tel'] ?? '')),
            'plano'   => trim(mb_substr((string)($_POST['plano'] ?? ''), 0, 40)),
            'criacao_valor'    => money_in((string)($_POST['criacao_valor'] ?? '0')),
            'criacao_parcelas' => max(1, min(12, (int)($_POST['criacao_parcelas'] ?? 1))),
            'criacao_venc'     => valid_date((string)($_POST['criacao_venc'] ?? '')) ? (string)$_POST['criacao_venc'] : '',
            'valor'   => money_in((string)($_POST['valor'] ?? '0')),
            'dia'     => max(1, min(31, (int)($_POST['dia'] ?? 10))),
            'inicio'  => valid_ym((string)($_POST['inicio'] ?? '')) ? (string)$_POST['inicio'] : $curYM,
            'meses'   => in_array((int)($_POST['meses'] ?? 12), [0, 6, 12], true) ? (int)$_POST['meses'] : 12,
            'status'  => in_array($_POST['status'] ?? '', ['ativo', 'pausado', 'encerrado'], true) ? $_POST['status'] : 'ativo',
            'site'    => trim(mb_substr((string)($_POST['site'] ?? ''), 0, 120)),
            'obs'     => trim(mb_substr((string)($_POST['obs'] ?? ''), 0, 500)),
        ];
        if ($c['nome'] === '') go('p=cliente' . ($id ? '&id=' . urlencode($id) : ''), 'Informe pelo menos o nome do contato.');
        if ($c['criacao_valor'] > 0 && $c['criacao_venc'] === '') go('p=cliente' . ($id ? '&id=' . urlencode($id) : ''), 'Informe a data de vencimento da criação.');
        $newId = $id;
        db_tx(function (&$d) use ($id, $c, &$newId) {
            foreach ($d['clientes'] as &$x) if ($x['id'] === $id) { $x = array_merge($x, $c); return; }
            unset($x);
            $newId = uid();
            $d['clientes'][] = ['id' => $newId, 'criado' => date('Y-m-d')] + $c;
        });
        go('p=cliente&id=' . urlencode($newId), 'Cliente salvo.');
    }
    if ($a === 'cliente_excluir') {
        $id = (string)($_POST['id'] ?? '');
        db_tx(function (&$d) use ($id) {
            $d['clientes'] = array_values(array_filter($d['clientes'], fn($x) => $x['id'] !== $id));
            $d['pagamentos'] = array_values(array_filter($d['pagamentos'], fn($x) => $x['cliente_id'] !== $id));
            foreach ($d['lembretes'] as &$l) if (($l['cliente_id'] ?? '') === $id) $l['cliente_id'] = '';
        });
        go('p=clientes', 'Cliente excluído.');
    }
    if ($a === 'pagar') {
        $cid = (string)($_POST['cliente_id'] ?? ''); $tipo = ($_POST['tipo'] ?? '') === 'c' ? 'c' : 'm'; $ref = (string)($_POST['ref'] ?? '');
        $data = valid_date((string)($_POST['data'] ?? '')) ? (string)$_POST['data'] : $today;
        $forma = in_array($_POST['forma'] ?? '', ['Pix', 'Cartão', 'Dinheiro', 'Outro'], true) ? $_POST['forma'] : 'Pix';
        $valor = money_in((string)($_POST['valor'] ?? '0'));
        $back = safe_back((string)($_POST['back'] ?? ''));
        if (($tipo === 'm' && !valid_ym($ref)) || ($tipo === 'c' && !preg_match('/^\d{1,2}$/', $ref))) go($back, 'Cobrança inválida.');
        db_tx(function (&$d) use ($cid, $tipo, $ref, $data, $forma, $valor) {
            $found = false; foreach ($d['clientes'] as $x) if ($x['id'] === $cid) $found = true;
            if (!$found) return;
            foreach ($d['pagamentos'] as $p) if ($p['cliente_id'] === $cid && ($p['tipo'] ?? 'm') === $tipo && ($p['ref'] ?? $p['mes'] ?? '') === $ref) return;
            $d['pagamentos'][] = ['id' => uid(), 'cliente_id' => $cid, 'tipo' => $tipo, 'ref' => $ref, 'valor' => $valor, 'data' => $data, 'forma' => $forma];
        });
        go($back, 'Pagamento registrado.');
    }
    if ($a === 'despagar') {
        $pid = (string)($_POST['id'] ?? '');
        db_tx(function (&$d) use ($pid) { $d['pagamentos'] = array_values(array_filter($d['pagamentos'], fn($x) => $x['id'] !== $pid)); });
        go(safe_back((string)($_POST['back'] ?? '')), 'Pagamento desfeito.');
    }
    if ($a === 'lembrete_novo') {
        $texto = trim(mb_substr((string)($_POST['texto'] ?? ''), 0, 200));
        $data = valid_date((string)($_POST['data'] ?? '')) ? (string)$_POST['data'] : $today;
        $cid = (string)($_POST['cliente_id'] ?? '');
        if ($texto === '') go('p=lembretes', 'Escreva o lembrete.');
        db_tx(function (&$d) use ($texto, $data, $cid) { $d['lembretes'][] = ['id' => uid(), 'texto' => $texto, 'data' => $data, 'cliente_id' => $cid, 'feito' => false]; });
        go('p=lembretes', 'Lembrete criado.');
    }
    if ($a === 'lembrete_feito' || $a === 'lembrete_excluir') {
        $id = (string)($_POST['id'] ?? '');
        db_tx(function (&$d) use ($id, $a) {
            if ($a === 'lembrete_excluir') { $d['lembretes'] = array_values(array_filter($d['lembretes'], fn($x) => $x['id'] !== $id)); return; }
            foreach ($d['lembretes'] as &$l) if ($l['id'] === $id) $l['feito'] = empty($l['feito']);
        });
        go(safe_back((string)($_POST['back'] ?? 'p=lembretes')));
    }
    if ($a === 'config') {
        $d0 = default_config();
        $new = [
            'pix' => trim(mb_substr((string)($_POST['pix'] ?? ''), 0, 120)),
            'pix_nome' => trim(mb_substr((string)($_POST['pix_nome'] ?? ''), 0, 80)),
            'pix_banco' => trim(mb_substr((string)($_POST['pix_banco'] ?? ''), 0, 60)),
            'assinatura' => trim(mb_substr((string)($_POST['assinatura'] ?? ''), 0, 80)),
            'aviso_dias' => max(1, min(15, (int)($_POST['aviso_dias'] ?? 3))),
            'tpl_aviso' => trim(mb_substr(str_replace("\r", '', (string)($_POST['tpl_aviso'] ?? '')), 0, 1000)) ?: $d0['tpl_aviso'],
            'tpl_hoje' => trim(mb_substr(str_replace("\r", '', (string)($_POST['tpl_hoje'] ?? '')), 0, 1000)) ?: $d0['tpl_hoje'],
            'tpl_atraso' => trim(mb_substr(str_replace("\r", '', (string)($_POST['tpl_atraso'] ?? '')), 0, 1000)) ?: $d0['tpl_atraso'],
        ];
        if (!empty($_POST['restaurar'])) { $new['tpl_aviso'] = $d0['tpl_aviso']; $new['tpl_hoje'] = $d0['tpl_hoje']; $new['tpl_atraso'] = $d0['tpl_atraso']; }
        db_tx(function (&$d) use ($new) { $d['config'] = array_merge($d['config'], $new); });
        go('p=config', 'Ajustes salvos.');
    }
    if ($a === 'senha') {
        $s1 = (string)($_POST['s1'] ?? '');
        if (!password_verify((string)($_POST['atual'] ?? ''), $cfg['senha_hash'])) go('p=config', 'Senha atual incorreta.');
        if (strlen($s1) < 10 || $s1 !== (string)($_POST['s2'] ?? '')) go('p=config', 'A nova senha precisa ter 10+ caracteres e ser igual nos dois campos.');
        db_tx(function (&$d) use ($s1) { $d['config']['senha_hash'] = password_hash($s1, PASSWORD_DEFAULT); });
        session_regenerate_id(true);
        go('p=config', 'Senha alterada.');
    }
    go('p=' . urlencode($page));
}

/* ---------- Cálculos ---------- */
$paid = paid_map($db);
$clientsById = []; foreach ($db['clientes'] as $c) $clientsById[$c['id']] = $c;
$aviso = (int)$cfg['aviso_dias'];
$ag = agenda($db, $today);
$recebido = 0.0; $pagosMes = [];
foreach ($db['pagamentos'] as $p) if (substr((string)$p['data'], 0, 7) === $curYM) { $recebido += (float)$p['valor']; $pagosMes[] = $p; }
usort($pagosMes, fn($x, $y) => strcmp($y['data'], $x['data']));
$emAberto = array_sum(array_map(fn($x) => $x['ch']['valor'], $ag['atraso']));
$lembHoje = array_values(array_filter($db['lembretes'], fn($l) => empty($l['feito']) && $l['data'] <= $today));
usort($lembHoje, fn($x, $y) => strcmp($x['data'], $y['data']));
$fimContrato = [];
foreach ($db['clientes'] as $c) {
    if ($c['status'] !== 'ativo' || (int)$c['meses'] <= 0) continue;
    $ms = contract_months($c, $today); if (!$ms) continue;
    $dias = days_between($today, due_month($c, end($ms)));
    if ($dias >= -15 && $dias <= 30) $fimContrato[] = ['c' => $c, 'ultimo' => end($ms), 'dias' => $dias];
}

/* ---------- Telas ---------- */
head_html('Painel · Anvora AI');
nav_html($page, count($lembHoje));
echo '<main class="in">';
if ($flash) echo '<div class="flash">' . h($flash) . '</div>';
if (trim((string)$cfg['pix']) === '' && $page !== 'config') echo '<a class="warnbox" href="?p=config">Cadastre a sua chave Pix em Ajustes para ela ir junto nas mensagens de cobrança.</a>';

if ($page === 'painel') { ?>
  <section class="stats">
    <div class="stat"><span>Recebido em <?= h(fym($curYM)) ?></span><b><?= brl($recebido) ?></b><small>de <?= brl($ag['previsto']) ?> com vencimento no mês</small></div>
    <div class="stat <?= $ag['atraso'] ? 'bad' : '' ?>"><span>Em atraso</span><b><?= count($ag['atraso']) ?></b><small><?= brl($emAberto) ?> em aberto</small></div>
    <div class="stat"><span>Clientes ativos</span><b><?= count(array_filter($db['clientes'], fn($c) => $c['status'] === 'ativo')) ?></b><small><?= count($db['clientes']) ?> cadastrados</small></div>
  </section>

  <?php if ($lembHoje): ?>
  <section class="card"><h2>Lembretes</h2><?php foreach ($lembHoje as $l) lembrete_row($l, $clientsById, 'p=painel', $today); ?></section>
  <?php endif; ?>

  <section class="card">
    <h2>Vence hoje <?= $ag['hoje'] ? '<span class="pill vence">' . count($ag['hoje']) . '</span>' : '' ?></h2>
    <?php if (!$ag['hoje']): ?><p class="empty">Nada vence hoje.</p><?php endif; ?>
    <?php foreach ($ag['hoje'] as $it) charge_row($it['c'], $it['ch'], $cfg, $today, $paid, 'p=painel', true); ?>
  </section>

  <section class="card">
    <h2>Em atraso <?= $ag['atraso'] ? '<span class="pill bad">' . count($ag['atraso']) . '</span>' : '' ?></h2>
    <?php if (!$ag['atraso']): ?><p class="empty">Nenhuma cobrança atrasada.</p><?php endif; ?>
    <?php foreach ($ag['atraso'] as $it) charge_row($it['c'], $it['ch'], $cfg, $today, $paid, 'p=painel', true); ?>
  </section>

  <section class="card">
    <h2>Próximos <?= $aviso ?> dias</h2>
    <?php if (!$ag['proximas']): ?><p class="empty">Nada vencendo nos próximos dias.</p><?php endif; ?>
    <?php foreach ($ag['proximas'] as $it) charge_row($it['c'], $it['ch'], $cfg, $today, $paid, 'p=painel', true); ?>
  </section>

  <?php if ($fimContrato): ?>
  <section class="card">
    <h2>Contratos terminando</h2>
    <p class="muted">Bom momento para oferecer a renovação.</p>
    <?php foreach ($fimContrato as $f): ?>
      <a class="row" href="?p=cliente&id=<?= h($f['c']['id']) ?>"><span><b><?= h($f['c']['nome']) ?></b> · <?= h($f['c']['negocio']) ?></span><span class="muted">última mensalidade <?= h(fym($f['ultimo'])) ?> · <?= $f['dias'] >= 0 ? 'em ' . $f['dias'] . ' dias' : 'já terminou' ?></span></a>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>

  <?php if ($pagosMes): ?>
  <section class="card">
    <h2>Recebidos em <?= h(fym($curYM)) ?></h2>
    <?php foreach ($pagosMes as $p): $c = $clientsById[$p['cliente_id']] ?? null; if (!$c) continue; ?>
      <div class="row"><span><b><?= h($c['nome']) ?></b> · <?= $p['tipo'] === 'c' ? 'criação' : 'mensalidade ' . h(fym($p['ref'])) ?></span><span class="muted"><?= brl($p['valor']) ?> · <?= h($p['forma']) ?> em <?= h(fdm($p['data'])) ?></span></div>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>

<?php } elseif ($page === 'clientes') {
    $lista = $db['clientes'];
    $ordem = ['ativo' => 0, 'pausado' => 1, 'encerrado' => 2];
    usort($lista, fn($x, $y) => [$ordem[$x['status']] ?? 3, mb_strtolower($x['nome'])] <=> [$ordem[$y['status']] ?? 3, mb_strtolower($y['nome'])]);
?>
  <div class="bar"><h1>Clientes</h1><a class="btn" href="?p=cliente">+ Novo cliente</a></div>
  <?php if (!$lista): ?><section class="card"><p class="empty">Nenhum cliente ainda. Cadastre o primeiro.</p></section><?php endif; ?>
  <?php foreach ($lista as $c):
      $chs = client_charges($c, $today);
      $atr = count(array_filter($chs, fn($ch) => !isset($paid[$c['id'] . '|' . $ch['tipo'] . '|' . $ch['ref']]) && $ch['due'] < $today)); ?>
    <a class="card client" href="?p=cliente&id=<?= h($c['id']) ?>">
      <div class="ct"><b><?= h($c['nome']) ?></b><span class="pill <?= h($c['status']) ?>"><?= h($c['status']) ?></span><?php if ($atr && $c['status'] === 'ativo'): ?><span class="pill bad"><?= $atr ?> em atraso</span><?php endif; ?></div>
      <div class="muted"><?= h($c['negocio'] ?: '—') ?> · <?= h($c['plano'] ?: 'sem plano') ?></div>
      <div class="muted">
        <?php if ((float)($c['criacao_valor'] ?? 0) > 0): ?>Criação <?= brl($c['criacao_valor']) ?> · <?php endif; ?>
        <?php if ((float)$c['valor'] > 0): ?>Mensalidade <?= brl($c['valor']) ?> todo dia <?= (int)$c['dia'] ?><?php else: ?>Sem mensalidade<?php endif; ?>
      </div>
    </a>
  <?php endforeach; ?>

<?php } elseif ($page === 'cliente') {
    $id = (string)($_GET['id'] ?? '');
    $c = $clientsById[$id] ?? null;
    $isNew = !$c;
    $c = array_merge(['id' => '', 'nome' => '', 'negocio' => '', 'tel' => '', 'plano' => 'Essencial', 'criacao_valor' => 0, 'criacao_parcelas' => 1, 'criacao_venc' => '',
        'valor' => 39.90, 'dia' => 15, 'inicio' => $curYM, 'meses' => 12, 'status' => 'ativo', 'site' => '', 'obs' => ''], $c ?? []);
    $back = 'p=cliente&id=' . $c['id'];
?>
  <div class="bar"><h1><?= $isNew ? 'Novo cliente' : h($c['nome']) ?></h1><a class="link" href="?p=clientes">‹ Clientes</a></div>
  <?php if (!$isNew):
      $chs = client_charges($c, $today);
      $cri = array_values(array_filter($chs, fn($x) => $x['tipo'] === 'c'));
      $men = array_values(array_filter($chs, fn($x) => $x['tipo'] === 'm')); ?>
    <?php if ($c['negocio'] || $c['tel']): ?><p class="muted" style="margin:-6px 0 14px"><?= h($c['negocio']) ?><?= $c['tel'] ? ' · ' . h($c['tel']) : '' ?></p><?php endif; ?>
    <section class="card">
      <h2>Criação do site</h2>
      <?php if (!$cri): ?><p class="empty">Sem valor de criação. Preencha em "Editar dados", lá embaixo.</p><?php endif; ?>
      <?php foreach ($cri as $ch) charge_row($c, $ch, $cfg, $today, $paid, $back, false); ?>
    </section>
    <section class="card">
      <h2>Mensalidades</h2>
      <?php if (!$men): ?><p class="empty">Sem mensalidade. Preencha em "Editar dados", lá embaixo.</p><?php endif; ?>
      <?php foreach ($men as $ch) charge_row($c, $ch, $cfg, $today, $paid, $back, false); ?>
    </section>
  <?php endif; ?>

  <section class="card">
    <h2><?= $isNew ? 'Dados do cliente' : 'Editar dados' ?></h2>
    <form method="post" class="grid">
      <?= csrf_field() ?><input type="hidden" name="a" value="cliente_salvar"><input type="hidden" name="id" value="<?= h($c['id']) ?>">
      <label>Nome do contato<input name="nome" value="<?= h($c['nome']) ?>" required placeholder="Ex.: Maria"></label>
      <label>Negócio<input name="negocio" value="<?= h($c['negocio']) ?>" placeholder="Ex.: Studio Bella"></label>
      <label>WhatsApp com DDD<input name="tel" value="<?= h($c['tel']) ?>" inputmode="tel" placeholder="12 99999-9999"></label>
      <label>Plano<select name="plano"><?php foreach (['Essencial', 'Profissional', 'Placa NFC', 'Outro'] as $pl): ?><option <?= $c['plano'] === $pl ? 'selected' : '' ?>><?= h($pl) ?></option><?php endforeach; ?></select></label>

      <h3 class="full sub">Criação do site</h3>
      <label>Valor total (R$)<input name="criacao_valor" value="<?= (float)$c['criacao_valor'] > 0 ? h(number_format((float)$c['criacao_valor'], 2, ',', '.')) : '' ?>" inputmode="decimal" placeholder="Ex.: 1.000,00"></label>
      <label>Parcelas<select name="criacao_parcelas"><?php for ($i = 1; $i <= 12; $i++): ?><option value="<?= $i ?>" <?= (int)$c['criacao_parcelas'] === $i ? 'selected' : '' ?>><?= $i === 1 ? 'À vista (1x)' : $i . 'x' ?></option><?php endfor; ?></select></label>
      <label class="full">Vencimento <?= (int)$c['criacao_parcelas'] > 1 ? 'da 1ª parcela' : '' ?><input type="date" name="criacao_venc" value="<?= h($c['criacao_venc']) ?>"><small class="hint">Com parcelas, as seguintes vencem no mesmo dia dos meses seguintes.</small></label>

      <h3 class="full sub">Mensalidade</h3>
      <label>Valor por mês (R$)<input name="valor" value="<?= (float)$c['valor'] > 0 ? h(number_format((float)$c['valor'], 2, ',', '.')) : '' ?>" inputmode="decimal" placeholder="Ex.: 39,90"></label>
      <label>Vence todo dia<input type="number" name="dia" min="1" max="31" value="<?= (int)$c['dia'] ?>"></label>
      <label>Primeira mensalidade<input type="month" name="inicio" value="<?= h($c['inicio']) ?>"></label>
      <label>Contrato<select name="meses"><?php foreach ([12 => '12 meses', 6 => '6 meses', 0 => 'Sem prazo'] as $v => $lb): ?><option value="<?= $v ?>" <?= (int)$c['meses'] === $v ? 'selected' : '' ?>><?= $lb ?></option><?php endforeach; ?></select></label>

      <h3 class="full sub">Outros</h3>
      <label>Situação<select name="status"><?php foreach (['ativo' => 'Ativo', 'pausado' => 'Pausado (não cobra)', 'encerrado' => 'Encerrado'] as $v => $lb): ?><option value="<?= $v ?>" <?= $c['status'] === $v ? 'selected' : '' ?>><?= $lb ?></option><?php endforeach; ?></select></label>
      <label>Site do cliente<input name="site" value="<?= h($c['site']) ?>" placeholder="exemplo.com.br"></label>
      <label class="full">Observações<textarea name="obs" rows="3"><?= h($c['obs']) ?></textarea></label>
      <button class="btn full"><?= $isNew ? 'Cadastrar cliente' : 'Salvar alterações' ?></button>
    </form>
  </section>
  <?php if (!$isNew): ?>
  <form method="post" onsubmit="return confirm('Excluir este cliente e todo o histórico de pagamentos dele?')" style="text-align:center;margin-top:6px">
    <?= csrf_field() ?><input type="hidden" name="a" value="cliente_excluir"><input type="hidden" name="id" value="<?= h($c['id']) ?>"><button class="btn sm danger">Excluir cliente</button>
  </form>
  <?php endif; ?>

<?php } elseif ($page === 'lembretes') {
    $abertos = array_values(array_filter($db['lembretes'], fn($l) => empty($l['feito'])));
    $feitos = array_values(array_filter($db['lembretes'], fn($l) => !empty($l['feito'])));
    usort($abertos, fn($x, $y) => strcmp($x['data'], $y['data']));
    usort($feitos, fn($x, $y) => strcmp($y['data'], $x['data']));
?>
  <div class="bar"><h1>Lembretes</h1></div>
  <section class="card">
    <h2>Novo lembrete</h2>
    <form method="post" class="grid">
      <?= csrf_field() ?><input type="hidden" name="a" value="lembrete_novo">
      <label class="full">O que fazer<input name="texto" required placeholder="Ex.: cobrar a placa NFC extra"></label>
      <label>Quando<input type="date" name="data" value="<?= h($today) ?>" required></label>
      <label>Cliente (opcional)<select name="cliente_id"><option value="">—</option><?php foreach ($db['clientes'] as $c): ?><option value="<?= h($c['id']) ?>"><?= h($c['nome']) ?></option><?php endforeach; ?></select></label>
      <button class="btn full">Criar lembrete</button>
    </form>
  </section>
  <section class="card"><h2>A fazer</h2><?php if (!$abertos): ?><p class="empty">Nenhum lembrete pendente.</p><?php endif; ?><?php foreach ($abertos as $l) lembrete_row($l, $clientsById, 'p=lembretes', $today); ?></section>
  <?php if ($feitos): ?><section class="card"><h2>Feitos</h2><?php foreach (array_slice($feitos, 0, 20) as $l) lembrete_row($l, $clientsById, 'p=lembretes', $today); ?></section><?php endif; ?>

<?php } elseif ($page === 'config') {
    $vapidPub = vapid_keys()['pub']; ?>
  <div class="bar"><h1>Ajustes</h1></div>
  <section class="card">
    <h2>Notificações neste celular</h2>
    <p class="muted">Todo dia, a partir das <?= HORA_NOTIFICACAO ?>h, o painel avisa quem vence hoje, para quem é dia de mandar o aviso e o que está atrasado.</p>
    <p class="muted" id="pushInfo">No iPhone, funciona com o painel aberto pelo ícone na tela de início (adicionado pelo Safari).</p>
    <div class="acts">
      <button class="btn sm" type="button" id="pushOn">Ativar notificações</button>
      <button class="btn sm ghost2" type="button" id="pushTest">Enviar teste</button>
    </div>
    <p class="muted" id="pushMsg" style="margin-top:10px"><?= count($db['push']) ?> aparelho(s) cadastrado(s).</p>
  </section>
  <section class="card">
    <h2>Dados do Pix</h2>
    <p class="muted">Entram no fim das mensagens de cobrança.</p>
    <form method="post" class="grid">
      <?= csrf_field() ?><input type="hidden" name="a" value="config">
      <label class="full">Chave Pix<input name="pix" value="<?= h($cfg['pix']) ?>" placeholder="CPF, CNPJ, e-mail, telefone ou chave aleatória"></label>
      <label>Nome do favorecido<input name="pix_nome" value="<?= h($cfg['pix_nome']) ?>" placeholder="Como aparece no banco"></label>
      <label>Banco<input name="pix_banco" value="<?= h($cfg['pix_banco']) ?>" placeholder="Ex.: Mercado Pago"></label>
      <label>Assinatura<input name="assinatura" value="<?= h($cfg['assinatura']) ?>"></label>
      <label>Aviso quantos dias antes<input type="number" name="aviso_dias" min="1" max="15" value="<?= (int)$cfg['aviso_dias'] ?>"></label>

      <h3 class="full sub">Mensagens</h3>
      <p class="full muted" style="margin:0">Use {nome}, {negocio}, {descricao}, {valor}, {vencimento}, {prazo} e {pagamento} (os dados do Pix).</p>
      <label class="full">Aviso antes do vencimento<textarea name="tpl_aviso" rows="7"><?= h($cfg['tpl_aviso']) ?></textarea></label>
      <label class="full">No dia do vencimento<textarea name="tpl_hoje" rows="7"><?= h($cfg['tpl_hoje']) ?></textarea></label>
      <label class="full">Em atraso<textarea name="tpl_atraso" rows="7"><?= h($cfg['tpl_atraso']) ?></textarea></label>
      <label class="full chk"><input type="checkbox" name="restaurar" value="1"> Voltar as mensagens para o texto padrão</label>
      <button class="btn full">Salvar ajustes</button>
    </form>
  </section>
  <section class="card">
    <h2>Trocar senha</h2>
    <form method="post" class="grid">
      <?= csrf_field() ?><input type="hidden" name="a" value="senha">
      <label class="full">Senha atual<input type="password" name="atual" required autocomplete="current-password"></label>
      <label>Nova senha (10+ caracteres)<input type="password" name="s1" required minlength="10" autocomplete="new-password"></label>
      <label>Repita a nova senha<input type="password" name="s2" required minlength="10" autocomplete="new-password"></label>
      <button class="btn full">Trocar senha</button>
    </form>
  </section>
  <script>
  (function () {
    const KEY = <?= json_encode($vapidPub) ?>, CSRF = <?= json_encode($csrf) ?>, SW = <?= json_encode($self . '?sw=1') ?>;
    const msg = t => { document.getElementById('pushMsg').textContent = t; };
    const keyBytes = s => { s = s.replace(/-/g, '+').replace(/_/g, '/'); s += '='.repeat((4 - s.length % 4) % 4); return Uint8Array.from(atob(s), c => c.charCodeAt(0)); };
    const post = async data => {
      const fd = new FormData(); fd.append('csrf', CSRF); for (const k in data) fd.append(k, data[k]);
      const r = await fetch(location.pathname, { method: 'POST', body: fd, credentials: 'same-origin', cache: 'no-store' });
      const t = await r.text();
      try { return JSON.parse(t); }
      catch (_) { throw new Error('o servidor respondeu ' + r.status + ': ' + t.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 140)); }
    };
    const b64 = s => btoa(unescape(encodeURIComponent(s))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    document.getElementById('pushOn').onclick = async () => {
      try {
        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) { msg('Este navegador não aceita notificações. No iPhone, adicione o painel à tela de início pelo Safari e abra pelo ícone.'); return; }
        let step = 'registrar o app';
        try {
          const reg = await navigator.serviceWorker.register(SW, { scope: './' });
          await navigator.serviceWorker.ready;
          step = 'pedir permissão';
          const perm = await Notification.requestPermission();
          if (perm !== 'granted') { msg('A permissão de notificação foi negada. Libere em Ajustes do iPhone › Notificações › Painel Anvora e tente de novo.'); return; }
          step = 'criar a inscrição';
          let sub = await reg.pushManager.getSubscription();
          if (!sub) sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(KEY) });
          step = 'salvar no painel';
          const r = await post({ a: 'push_sub', sub64: b64(JSON.stringify(sub)) });
          msg(r.ok ? 'Pronto! Este celular vai receber as notificações. Toque em "Enviar teste".' : 'Não consegui cadastrar este aparelho.');
        } catch (e) { msg('Não foi possível ' + step + ': ' + e.message); }
      } catch (e) { msg('Erro: ' + e.message); }
    };
    document.getElementById('pushTest').onclick = async () => {
      msg('Enviando…');
      try { const r = await post({ a: 'push_teste' }); msg(r.total ? 'Enviado para ' + r.ok + ' de ' + r.total + ' aparelho(s).' : 'Nenhum aparelho cadastrado. Toque em "Ativar notificações" primeiro.'); }
      catch (e) { msg('Falha ao enviar: ' + e.message); }
    };
  })();
  </script>
<?php } else { echo '<section class="card"><p class="empty">Página não encontrada.</p></section>'; } ?>
</main>
<script>if ('serviceWorker' in navigator) navigator.serviceWorker.register(<?= json_encode($self . '?sw=1') ?>, { scope: './' }).catch(() => {});</script>
</body></html>
<?php
exit;

/* ---------- Componentes ---------- */
function charge_row(array $c, array $ch, array $cfg, string $today, array $paid, string $back, bool $showClient): void {
    $p = $paid[$c['id'] . '|' . $ch['tipo'] . '|' . $ch['ref']] ?? null;
    $diff = days_between($today, $ch['due']);
    $aviso = (int)$cfg['aviso_dias'];
    $st = $p ? 'pago' : ($diff < 0 ? 'atrasado' : ($diff === 0 ? 'hoje' : ($diff <= $aviso ? 'perto' : 'futuro'))); ?>
  <div class="ch <?= $st ?>">
    <div class="cht">
      <div>
        <?php if ($showClient): ?><a class="cn" href="?p=cliente&id=<?= h($c['id']) ?>"><?= h($c['nome']) ?></a> <span class="muted"><?= h($c['negocio']) ?></span><br><?php endif; ?>
        <b class="cl"><?= h($ch['label']) ?></b> · <?= brl($ch['valor']) ?>
        <small>vence <?= h(fdate($ch['due'])) ?></small>
      </div>
      <div>
        <?php if ($p): ?><span class="pill ativo">pago <?= h(fdm($p['data'])) ?></span>
        <?php elseif ($st === 'atrasado'): ?><span class="pill bad"><?= -$diff ?> dia<?= $diff === -1 ? '' : 's' ?> de atraso</span>
        <?php elseif ($st === 'hoje'): ?><span class="pill vence">vence hoje</span>
        <?php elseif ($st === 'perto'): ?><span class="pill <?= $diff === $aviso ? 'vence' : '' ?>"><?= $diff === $aviso ? 'dia do aviso' : 'em ' . $diff . ' dia' . ($diff === 1 ? '' : 's') ?></span><?php endif; ?>
      </div>
    </div>
    <div class="acts">
      <?php if ($p): ?>
        <span class="muted"><?= brl($p['valor']) ?> · <?= h($p['forma']) ?></span>
        <form method="post" onsubmit="return confirm('Desfazer este pagamento?')"><?= csrf_field() ?><input type="hidden" name="a" value="despagar"><input type="hidden" name="id" value="<?= h($p['id']) ?>"><input type="hidden" name="back" value="<?= h($back) ?>"><button class="btn xs ghost2">Desfazer</button></form>
      <?php else: ?>
        <?php if ($c['tel']): ?>
          <a class="btn xs wa2" target="_blank" rel="noopener" href="<?= h(wa_link($cfg, 'aviso', $c, $ch, $today)) ?>">Aviso de <?= $aviso ?> dias</a>
          <a class="btn xs wa" target="_blank" rel="noopener" href="<?= h(wa_link($cfg, 'hoje', $c, $ch, $today)) ?>">Vence hoje</a>
          <?php if ($st === 'atrasado'): ?><a class="btn xs late" target="_blank" rel="noopener" href="<?= h(wa_link($cfg, 'atraso', $c, $ch, $today)) ?>">Em atraso</a><?php endif; ?>
        <?php else: ?><span class="muted">Cadastre o WhatsApp do cliente</span><?php endif; ?>
        <details class="pay"><summary class="btn xs ghost2">Marcar pago</summary>
          <form method="post" class="payf"><?= csrf_field() ?>
            <input type="hidden" name="a" value="pagar"><input type="hidden" name="cliente_id" value="<?= h($c['id']) ?>"><input type="hidden" name="tipo" value="<?= h($ch['tipo']) ?>"><input type="hidden" name="ref" value="<?= h($ch['ref']) ?>"><input type="hidden" name="back" value="<?= h($back) ?>">
            <label>Valor<input name="valor" inputmode="decimal" value="<?= h(number_format((float)$ch['valor'], 2, ',', '.')) ?>"></label>
            <label>Data<input type="date" name="data" value="<?= h($today) ?>"></label>
            <label class="full">Forma<select name="forma"><option>Pix</option><option>Cartão</option><option>Dinheiro</option><option>Outro</option></select></label>
            <button class="btn sm full">Confirmar pagamento</button>
          </form>
        </details>
      <?php endif; ?>
    </div>
  </div>
<?php }

function lembrete_row(array $l, array $clientsById, string $back, string $today): void {
    $c = $clientsById[$l['cliente_id'] ?? ''] ?? null;
    $late = empty($l['feito']) && $l['data'] < $today; ?>
  <div class="lrow <?= !empty($l['feito']) ? 'done' : '' ?>">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="a" value="lembrete_feito"><input type="hidden" name="id" value="<?= h($l['id']) ?>"><input type="hidden" name="back" value="<?= h($back) ?>">
      <button class="chk" aria-label="<?= !empty($l['feito']) ? 'Reabrir' : 'Marcar como feito' ?>"><?= !empty($l['feito']) ? '✓' : '' ?></button></form>
    <div class="lt">
      <div><?= h($l['texto']) ?></div>
      <small class="<?= $late ? 'late' : '' ?>"><?= h(fdate($l['data'])) ?><?= $late ? ' · atrasado' : '' ?><?php if ($c): ?> · <a href="?p=cliente&id=<?= h($c['id']) ?>"><?= h($c['nome']) ?></a><?php endif; ?></small>
    </div>
    <form method="post" onsubmit="return confirm('Excluir lembrete?')"><?= csrf_field() ?><input type="hidden" name="a" value="lembrete_excluir"><input type="hidden" name="id" value="<?= h($l['id']) ?>"><input type="hidden" name="back" value="<?= h($back) ?>"><button class="x" aria-label="Excluir">×</button></form>
  </div>
<?php }

function nav_html(string $page, int $nLemb): void { ?>
<header class="top">
  <div class="in tb"><strong><img class="logo" src="/favicon.png" alt=""> Painel Anvora AI</strong><a class="ghost" href="?p=sair">Sair</a></div>
  <nav class="in">
    <?php foreach (['painel' => 'Hoje', 'clientes' => 'Clientes', 'lembretes' => 'Lembretes', 'config' => 'Ajustes'] as $k => $v): ?>
      <a href="?p=<?= $k ?>" class="<?= ($page === $k || ($k === 'clientes' && $page === 'cliente')) ? 'on' : '' ?>"><?= $v ?><?= $k === 'lembretes' && $nLemb ? ' <i>' . $nLemb . '</i>' : '' ?></a>
    <?php endforeach; ?>
  </nav>
</header>
<?php }

function auth_page(string $title, string $sub, string $err, bool $setup): never {
    head_html($title); ?>
<div class="auth"><div class="card">
  <img class="logo big" src="/favicon.png" alt="">
  <h1><?= h($title) ?></h1><p class="muted"><?= h($sub) ?></p>
  <form method="post" class="grid" style="grid-template-columns:1fr">
    <?= csrf_field() ?>
    <?php if ($setup): ?>
      <label>Código de instalação<input name="codigo" required autocomplete="off" autofocus></label>
      <label>Nova senha (mínimo 10 caracteres)<input type="password" name="s1" required minlength="10" autocomplete="new-password"></label>
      <label>Repita a senha<input type="password" name="s2" required minlength="10" autocomplete="new-password"></label>
      <button class="btn">Criar senha e entrar</button>
    <?php else: ?>
      <label>Senha<input type="password" name="senha" required autocomplete="current-password" autofocus></label>
      <button class="btn">Entrar</button>
    <?php endif; ?>
  </form>
  <?php if ($err): ?><p class="err"><?= h($err) ?></p><?php endif; ?>
</div></div></body></html>
<?php exit; }

function head_html(string $title): void { global $self; ?><!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#03050C"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent"><meta name="apple-mobile-web-app-title" content="Painel Anvora">
<title><?= h($title) ?></title>
<link rel="icon" href="/favicon.png"><link rel="apple-touch-icon" href="/apple-touch-icon.png"><link rel="manifest" href="<?= h($self) ?>?manifest=1">
<style>
:root{--ink:#03050C;--bg:#070B16;--card:#0D1424;--line:#1C2640;--text:#EEF2FA;--muted:#93A0BB;--blue:#1F6BFF;--cyan:#2AAEFF;--ok:#2FBF71;--bad:#FF6B6B;--warn:#F5B942}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--text);font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;-webkit-font-smoothing:antialiased;padding-bottom:env(safe-area-inset-bottom)}
a{color:inherit}
.in{max-width:760px;margin:0 auto;padding-left:16px;padding-right:16px}
.top{background:var(--ink);border-bottom:1px solid var(--line);position:sticky;top:0;z-index:5;padding-top:env(safe-area-inset-top)}
.tb{display:flex;justify-content:space-between;align-items:center;padding-top:14px;padding-bottom:8px}
.tb strong{display:flex;align-items:center;gap:10px;font-size:16px}
.logo{display:inline-block;width:28px;height:28px;border-radius:8px;object-fit:contain;background:var(--ink)}
.logo.big{display:block;width:48px;height:48px;border-radius:12px;margin-bottom:14px}
.ghost{color:var(--muted);text-decoration:none;font-size:14px}
nav{display:flex;gap:4px;overflow-x:auto;padding-bottom:10px;scrollbar-width:none}
nav a{white-space:nowrap;text-decoration:none;color:var(--muted);padding:7px 13px;border-radius:999px;font-size:14px}
nav a.on{background:var(--blue);color:#fff;font-weight:600}
nav a i{font-style:normal;background:var(--bad);color:#fff;border-radius:999px;padding:0 6px;font-size:11px;margin-left:2px}
main{padding-top:18px;padding-bottom:48px}
h1{font-size:22px;margin:0}
h2{font-size:16px;margin:0 0 10px;display:flex;align-items:center;gap:8px}
h3.sub{font-size:13px;letter-spacing:.08em;text-transform:uppercase;color:var(--cyan);margin:10px 0 -2px;padding-top:12px;border-top:1px solid var(--line)}
.bar{display:flex;justify-content:space-between;align-items:center;margin-bottom:14px;gap:12px}
.card{display:block;background:var(--card);border:1px solid var(--line);border-radius:16px;padding:16px;margin-bottom:14px;text-decoration:none}
.muted{color:var(--muted);font-size:14px}
.hint{display:block;color:var(--muted);font-size:12px;margin-top:4px;font-weight:400}
.empty{color:var(--muted);text-align:center;padding:10px 0;margin:0}
.flash{background:rgba(47,191,113,.12);border:1px solid rgba(47,191,113,.35);color:#9BE7BE;padding:10px 14px;border-radius:12px;margin-bottom:14px;font-weight:500}
.warnbox{display:block;background:rgba(245,185,66,.1);border:1px solid rgba(245,185,66,.35);color:#F7D58C;padding:10px 14px;border-radius:12px;margin-bottom:14px;font-size:14px;text-decoration:none}
.stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin-bottom:14px}
.stat{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:14px;display:flex;flex-direction:column;gap:2px;min-width:0}
.stat span{font-size:12px;color:var(--muted)}
.stat b{font-size:21px;font-variant-numeric:tabular-nums;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.stat small{font-size:12px;color:var(--muted)}
.stat.bad{border-color:rgba(255,107,107,.45)} .stat.bad b{color:var(--bad)}
@media(max-width:520px){.stats{grid-template-columns:1fr 1fr}.stats .stat:first-child{grid-column:1/-1}}
.btn{display:inline-block;border:0;background:var(--blue);color:#fff;font-weight:600;font-size:15px;font-family:inherit;line-height:1.1;padding:13px 16px;border-radius:12px;cursor:pointer;text-decoration:none;text-align:center}
.btn.sm{padding:10px 13px;font-size:14px;border-radius:10px}
.btn.xs{padding:9px 11px;font-size:13px;border-radius:10px}
.btn.ghost2{background:transparent;color:var(--text);border:1px solid var(--line)}
.btn.danger{background:transparent;color:var(--bad);border:1px solid rgba(255,107,107,.4)}
.btn.wa{background:#1FA855}
.btn.wa2{background:transparent;color:#5FD88F;border:1px solid rgba(31,168,85,.6)}
.btn.late{background:#C2413B}
.link{color:var(--cyan);text-decoration:none;font-weight:500}
.pill{display:inline-block;font-size:11px;font-weight:700;letter-spacing:.3px;text-transform:uppercase;padding:2px 8px;border-radius:999px;background:rgba(147,160,187,.15);color:var(--muted);vertical-align:middle;white-space:nowrap}
.pill.bad{background:rgba(255,107,107,.15);color:var(--bad)}
.pill.vence{background:rgba(245,185,66,.15);color:var(--warn)}
.pill.ativo{background:rgba(47,191,113,.15);color:var(--ok)}
.pill.pausado{background:rgba(245,185,66,.15);color:var(--warn)}
.pill.encerrado{background:rgba(147,160,187,.15);color:var(--muted)}
.ch{border-top:1px solid var(--line);padding:12px 0}
.card > .ch:first-of-type{border-top:0;padding-top:2px}
.cht{display:flex;justify-content:space-between;gap:10px;align-items:flex-start}
.cht small{display:block;color:var(--muted);font-size:12px}
.cn{font-weight:700;text-decoration:none;font-size:15px}
.ch.atrasado .cl{color:var(--bad)} .ch.hoje .cl,.ch.perto .cl{color:var(--warn)} .ch.pago{opacity:.75} .ch.futuro .cl{color:var(--text)}
.acts{display:flex;flex-wrap:wrap;gap:8px;margin-top:10px;align-items:center}
details.pay summary{list-style:none} details.pay summary::-webkit-details-marker{display:none}
details.pay[open]{flex-basis:100%} details.pay[open] summary{background:var(--line)}
.payf{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:8px;padding:12px;border:1px solid var(--line);border-radius:12px;background:var(--bg)}
.row{display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;padding:10px 0;border-top:1px solid var(--line);text-decoration:none;font-size:14px}
.card > .row:first-of-type{border-top:0}
.client .ct{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:2px}
.client .ct b{font-size:16px}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:10px 12px}
@media(max-width:520px){.grid{grid-template-columns:1fr}}
.full{grid-column:1/-1}
label{display:block;font-size:13px;font-weight:500;color:var(--muted)}
label.chk{display:flex;align-items:center;gap:8px;color:var(--text);font-size:14px}
label.chk input{width:auto;margin:0}
input,select,textarea{display:block;width:100%;margin-top:4px;border:1px solid var(--line);border-radius:10px;padding:11px;font-size:16px;line-height:1.4;font-family:inherit;color:var(--text);background:var(--bg)}
textarea{resize:vertical}
input:focus,select:focus,textarea:focus{outline:2px solid var(--blue);outline-offset:0;border-color:transparent}
.lrow{display:flex;gap:12px;align-items:flex-start;padding:10px 0;border-top:1px solid var(--line)}
.card > .lrow:first-of-type{border-top:0}
.lrow .lt{flex:1;min-width:0} .lrow small{color:var(--muted)} .lrow small.late{color:var(--bad)} .lrow small a{color:var(--cyan);text-decoration:none}
.lrow.done .lt div{text-decoration:line-through;color:var(--muted)}
.lrow .chk{width:26px;height:26px;border-radius:8px;border:1.5px solid var(--muted);background:transparent;color:var(--ok);font-weight:800;cursor:pointer;margin-top:1px;padding:0}
.lrow.done .chk{border-color:var(--ok)}
.x{background:none;border:0;color:var(--muted);font-size:22px;line-height:1;cursor:pointer;padding:0 4px}
.auth{max-width:380px;margin:12vh auto;padding:0 16px}
.auth .card{padding:26px}
.auth h1{font-size:21px;margin-bottom:4px}
.err{color:var(--bad);font-weight:600;margin:12px 0 0}
</style></head><body>
<?php }
