<?php
// ──────────────────────────────────────────────────────────────
//  Central de Conexões — Configuração
//
//  As credenciais NÃO ficam neste arquivo (o repositório é público).
//  Elas ficam em api/config.local.php, que existe só no servidor e
//  é ignorado pelo git. Modelo: api/config.local.example.php
// ──────────────────────────────────────────────────────────────

// Se o PHP parar com erro fatal (ex.: aspas erradas no config.local.php,
// tabela faltando no banco), responde um JSON dizendo arquivo e linha, em
// vez de uma resposta vazia — que nas telas aparecia como "Unexpected end
// of JSON input". O texto do erro fica só no log: pode conter trecho de senha.
register_shutdown_function(function () {
    $e = error_get_last();
    if (!$e || headers_sent()) return;
    if (!in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) return;
    $arquivo = basename((string) $e['file']);
    $linha   = (int) $e['line'];
    $msg = $arquivo === 'config.local.php'
        ? "Erro de digitação no api/config.local.php, linha $linha (confira as aspas)."
        : "Erro interno no servidor ($arquivo, linha $linha).";
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
});

if (is_file(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}

if (!defined('DB_CHARSET')) define('DB_CHARSET', 'utf8mb4');
if (!defined('JWT_EXPIRY')) define('JWT_EXPIRY', 28800); // 8 horas em segundos

// ── Conexão PDO (singleton) ──────────────────────────────────
function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            // Não deixa a exceção subir: em PHP < 8.2, com display_errors
            // ligado, o stack trace do PDO pode exibir a senha do banco.
            error_log('[db] Falha ao conectar: ' . $e->getMessage());
            send_error('Banco de dados indisponível.', 500);
        }
    }
    return $pdo;
}

// ── Headers CORS/JSON ────────────────────────────────────────
function send_json($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { exit; }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function send_error(string $msg, int $code = 400): void {
    send_json(['error' => $msg], $code);
}

// ── JWT helpers ──────────────────────────────────────────────
function b64url_encode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}
function b64url_decode(string $data): string {
    return base64_decode(strtr($data, '-_', '+/'));
}

// Chave que assina os logins. Recusa chave ausente, curta, de exemplo
// ou a antiga, que ficou pública no histórico do git (comparada pelo
// SHA-256, para não precisar repetir o valor aqui).
function jwt_secret(): string {
    $secret = defined('JWT_SECRET') ? (string) JWT_SECRET : '';
    $vazada = 'c5f0f0af3eea8b87d54605d0a1e5fdb99d9fa8a87d204c0cf76fdb05cff944fc';
    if (strlen($secret) < 32
        || stripos($secret, 'TROQUE') === 0
        || hash_equals($vazada, hash('sha256', $secret))) {
        error_log('[config] JWT_SECRET ausente, curto (< 32), de exemplo ou vazado: gere um novo em api/config.local.php');
        send_error('Configuração do servidor incompleta.', 500);
    }
    return $secret;
}

function jwt_create(array $payload): string {
    $header  = b64url_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
    $payload = b64url_encode(json_encode($payload));
    $sig     = b64url_encode(hash_hmac('sha256', "$header.$payload", jwt_secret(), true));
    return "$header.$payload.$sig";
}

function jwt_verify(string $token): ?array {
    $parts = explode('.', $token);
    if (count($parts) !== 3) return null;
    [$h, $p, $s] = $parts;
    $expected = b64url_encode(hash_hmac('sha256', "$h.$p", jwt_secret(), true));
    if (!hash_equals($expected, $s)) return null;
    $data = json_decode(b64url_decode($p), true);
    if (!$data || ($data['exp'] ?? 0) < time()) return null;
    return $data;
}

// ── Requer autenticação ──────────────────────────────────────
function require_auth(): array {
    // Tenta pegar o Authorization de múltiplas fontes (compatível com OLS/LiteSpeed/Apache)
    $auth = $_SERVER['HTTP_AUTHORIZATION']
         ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
         ?? (function_exists('apache_request_headers') ? (apache_request_headers()['Authorization'] ?? '') : '')
         ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
        send_error('Token não fornecido', 401);
    }
    $payload = jwt_verify($m[1]);
    if (!$payload) send_error('Token inválido ou expirado', 401);
    return $payload;
}

function require_admin(): array {
    $user = require_auth();
    if (($user['role'] ?? '') !== 'admin') send_error('Acesso restrito a administradores', 403);
    return $user;
}

// Scripts de instalação (setup.php, migrate-downloads.php) só rodam se
// ALLOW_SETUP for true no config.local.php — ligue, rode e desligue.
function require_setup_enabled(): void {
    if (!defined('ALLOW_SETUP') || ALLOW_SETUP !== true) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        exit("Setup desativado. Para rodar, defina ALLOW_SETUP como true em api/config.local.php e desligue depois.\n");
    }
}

// ── Sem credenciais do banco, nada funciona: falha com mensagem genérica ──
foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'] as $const) {
    if (!defined($const)) {
        error_log("[config] $const não definido: crie api/config.local.php a partir de api/config.local.example.php");
        send_error('Configuração do servidor incompleta.', 500);
    }
}
