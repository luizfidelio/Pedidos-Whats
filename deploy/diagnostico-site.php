<?php
// ══════════════════════════════════════════════════════════════════════
//  netecia.com.br — DIAGNÓSTICO E REPARO DO SITE  (uso único)
//
//  Envie este arquivo para a public_html e abra no navegador:
//      https://netecia.com.br/diagnostico-site.php
//
//  Confere o PHP, os arquivos da API, a configuração, o banco de dados e
//  as respostas reais do login e da lista de downloads. Se a senha do
//  banco não bater (ex.: trocada no CyberPanel e não no arquivo) ou o
//  api/config.local.php tiver erro de digitação, pede a senha e regrava
//  o arquivo do jeito certo.
//
//  Nunca mostra senha, usuário nem nome do banco. Quando está tudo certo,
//  apaga a si mesmo.
//
//  Modelo do repositório: deploy/diagnostico-site.php
//  Gerado por deploy/gerar-diagnostico.py: __GERADO_EM__ (__COMMIT__)
// ══════════════════════════════════════════════════════════════════════

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: no-referrer');
@ini_set('display_errors', '0');

$RAIZ = __DIR__;
$API  = $RAIZ . '/api';

// api/config.php novo (sem senhas no código), embutido pelo gerador.
$CONFIG_NOVO     = base64_decode('__CONFIG_PHP_B64__');
$CONFIG_NOVO_SHA = '__CONFIG_PHP_SHA256__';
// Versões anteriores do config.php novo, que podem ser trocadas por esta.
$CONFIG_ANTERIORES = ['4bdda151bbdd8c0d407ce0a62ae88dc4522b8491c4f7e4b608686a7535191e13'];
// SHA-256 da chave de login antiga, que vazou no repositório público.
$JWT_VAZADA = 'c5f0f0af3eea8b87d54605d0a1e5fdb99d9fa8a87d204c0cf76fdb05cff944fc';
// Tabelas (e colunas) que o site usa.
$TABELAS = [
    'users'       => ['id', 'username', 'password_hash', 'name', 'role', 'active'],
    'downloads'   => ['id', 'title', 'description', 'url', 'category', 'sort_order', 'show_in_hub', 'active'],
    'hub_nodes'   => [],
    'adm_columns' => [],
    'adm_cards'   => [],
    'adm_links'   => [],
];
$ARQUIVOS_API = ['config.php', 'config.local.php', 'auth.php', 'downloads.php', 'serve.php', 'nodes.php', 'columns.php', 'users.php'];
$CREDENCIAIS  = ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'];
$LIMITE_TENTATIVAS = 10;

// ── Funções ──────────────────────────────────────────────────────────────

function dg_h($t) { return htmlspecialchars((string) $t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

// Linha do primeiro erro de sintaxe (0 = sem erro; null = não deu para conferir).
// Só a linha: a mensagem do PHP pode repetir um pedaço da senha.
function dg_erro_sintaxe($codigo) {
    if (!function_exists('token_get_all') || !defined('TOKEN_PARSE')) return null;
    try {
        token_get_all((string) $codigo, TOKEN_PARSE);
        return 0;
    } catch (ParseError $e) {
        return max(1, (int) $e->getLine());
    } catch (Throwable $e) {
        return null;
    }
}

// Lê os define('NOME', valor) de um arquivo SEM executá-lo. Entende os valores
// que o site usa (texto entre aspas, número, true/false).
// Devolve [valores, ilegíveis (nome => linha)].
function dg_ler_defines($codigo) {
    $valores = [];
    $ilegiveis = [];
    foreach (preg_split('/\r\n|\r|\n/', (string) $codigo) as $i => $linha) {
        $t = trim($linha);
        if (!preg_match('/^define\s*\(\s*([\'"])([A-Za-z_][A-Za-z0-9_]*)\1\s*,\s*(.*)$/s', $t, $m)) continue;
        $ok = false;
        $v = dg_literal($m[3], $ok);
        if ($ok) {
            $valores[$m[2]] = $v;
            unset($ilegiveis[$m[2]]);
        } elseif (!array_key_exists($m[2], $valores)) {
            $ilegiveis[$m[2]] = $i + 1;
        }
    }
    return [$valores, $ilegiveis];
}

function dg_literal($resto, &$ok) {
    $fim = '\s*\)\s*;\s*(?:(?:\/\/|#).*)?$';
    $ok = true;
    if (preg_match("/^'((?:[^'\\\\]|\\\\.)*)'" . $fim . '/s', $resto, $m)) {
        return strtr($m[1], ['\\\\' => '\\', "\\'" => "'"]);
    }
    if (preg_match('/^"([^"\\\\$]*)"' . $fim . '/s', $resto, $m)) return $m[1];
    if (preg_match('/^(true|false)' . $fim . '/i', $resto, $m)) return strtolower($m[1]) === 'true';
    if (preg_match('/^(-?\d+)' . $fim . '/', $resto, $m)) return (int) $m[1];
    $ok = false;
    return null;
}

function dg_conectar($host, $nome, $usuario, $senha) {
    if (!class_exists('PDO')) return [null, -1];
    try {
        $pdo = new PDO('mysql:host=' . $host . ';dbname=' . $nome . ';charset=utf8mb4', (string) $usuario, (string) $senha,
                       [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
        return [$pdo, 0];
    } catch (Throwable $e) {
        // A mensagem do MySQL traz o usuário do banco: para a tela vai só o código.
        $cod = preg_match('/\[(\d{4})\]/', $e->getMessage(), $m) ? (int) $m[1] : (int) $e->getCode();
        @error_log('[diagnostico-site] conexão ao banco falhou: código ' . $cod);
        return [null, $cod];
    }
}

function dg_explica_conexao($cod) {
    switch ((int) $cod) {
        case 1045:
            return 'O banco de dados <strong>recusou a senha</strong> (erro 1045). A senha gravada no arquivo de configuração não é a mesma do CyberPanel. '
                 . 'Isso acontece quando a senha é trocada no CyberPanel e o arquivo não é atualizado.';
        case 1044:
            return 'O usuário do banco não tem permissão nesse banco de dados (erro 1044).';
        case 1049:
            return 'O banco de dados configurado não existe (erro 1049).';
        case 1040:
            return 'O banco de dados está com conexões demais (erro 1040). Espere um minuto e recarregue esta página.';
        case 2002: case 2003: case 2006: case 2013:
            return 'O MariaDB (o banco de dados) <strong>não respondeu</strong> (erro ' . (int) $cod . '): ele provavelmente está parado.';
        case -1:
            return 'O PHP do site está sem o PDO (módulo de banco de dados).';
        default:
            return 'Não consegui conectar ao banco de dados (erro ' . (int) $cod . ').';
    }
}

function dg_tabelas($pdo, $tabelas) {
    $problemas = [];
    $contagem = [];
    foreach ($tabelas as $t => $colunas) {
        try {
            $tem = $pdo->query('SHOW COLUMNS FROM `' . $t . '`')->fetchAll(PDO::FETCH_COLUMN);
            $faltam = array_values(array_diff($colunas, $tem));
            if ($faltam) {
                $problemas[] = 'a tabela <code>' . $t . '</code> está sem a(s) coluna(s) <code>' . implode('</code>, <code>', $faltam) . '</code>';
            }
            if ($t === 'users' || $t === 'downloads') {
                $contagem[$t] = (int) $pdo->query('SELECT COUNT(*) FROM `' . $t . '`')->fetchColumn();
            }
        } catch (Throwable $e) {
            $problemas[] = 'a tabela <code>' . $t . '</code> não existe (ou não pode ser lida)';
        }
    }
    return [$problemas, $contagem];
}

function dg_chave_valida($chave, $vazada) {
    $chave = (string) $chave;
    return strlen($chave) >= 32
        && stripos($chave, 'TROQUE') !== 0
        && !hash_equals($vazada, hash('sha256', $chave));
}

// Chama a API do próprio site, como o navegador faz. null = não deu para chamar.
function dg_http($metodo, $url, $corpo = null) {
    if (function_exists('curl_init')) {
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Cache-Control: no-cache'],
        ]);
        if ($metodo === 'POST') {
            curl_setopt($c, CURLOPT_POST, true);
            curl_setopt($c, CURLOPT_POSTFIELDS, (string) $corpo);
        }
        $resp = curl_exec($c);
        $status = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
        curl_close($c);
        return $resp === false ? null : [$status, (string) $resp];
    }
    if (!ini_get('allow_url_fopen')) return null;
    $ctx = stream_context_create(['http' => [
        'method' => $metodo, 'header' => "Content-Type: application/json\r\nCache-Control: no-cache\r\n",
        'content' => (string) $corpo, 'timeout' => 12, 'ignore_errors' => true, 'follow_location' => 1, 'max_redirects' => 3,
    ]]);
    $resp = @file_get_contents($url, false, $ctx);
    if ($resp === false) return null;
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('#\s(\d{3})(\s|$)#', $http_response_header[0], $m)) $status = (int) $m[1];
    return [$status, (string) $resp];
}

// [ok?, texto] de uma resposta da API.
function dg_le_api($resp, $nome, $esperado) {
    if ($resp === null) return [null, 'Não consegui chamar ' . $nome . ' a partir do próprio servidor (alguns servidores bloqueiam isso; não é defeito).'];
    list($status, $corpo) = $resp;
    if (trim($corpo) === '') {
        return [false, $nome . ' respondeu <strong>vazio</strong> (HTTP ' . $status . '). É isso que aparece nas telas como "Unexpected end of JSON input".'];
    }
    $json = json_decode($corpo, true);
    if (!is_array($json)) {
        if ($status >= 500) return [false, $nome . ' respondeu erro HTTP ' . $status . ' (sem JSON).'];
        return [null, $nome . ' respondeu uma página em vez de JSON (HTTP ' . $status . '): não deu para concluir por este teste.'];
    }
    $ok = call_user_func($esperado, $status, $json);
    if ($ok) return [true, $ok];
    $erro = isset($json['error']) ? ': «' . dg_h(function_exists('mb_substr') ? mb_substr((string) $json['error'], 0, 160) : substr((string) $json['error'], 0, 160)) . '»' : '';
    return [false, $nome . ' respondeu erro HTTP ' . $status . $erro . '.'];
}

function dg_arquivo_tentativas() {
    return rtrim((string) sys_get_temp_dir(), '/\\') . '/diag-netecia-' . md5(__FILE__) . '.cnt';
}
function dg_tentativas() {
    $f = dg_arquivo_tentativas();
    return is_file($f) ? (int) @file_get_contents($f) : 0;
}
function dg_soma_tentativa() { @file_put_contents(dg_arquivo_tentativas(), (string) (dg_tentativas() + 1), LOCK_EX); }
function dg_zera_tentativas() { @unlink(dg_arquivo_tentativas()); }

// Grava trocando o arquivo de uma vez (nunca fica pela metade).
function dg_grava($destino, $conteudo) {
    $tmp = dirname($destino) . '/.' . basename($destino, '.php') . '.' . bin2hex(random_bytes(6)) . '.tmp.php';
    if (@file_put_contents($tmp, $conteudo, LOCK_EX) === false) return false;
    if (!@rename($tmp, $destino)) {
        @unlink($tmp);
        return false;
    }
    if (function_exists('opcache_invalidate')) @opcache_invalidate($destino, true);
    return true;
}

function dg_monta_local($cred, $jwt, $outros) {
    $l = [
        '<?php',
        '// Credenciais do site — regravado por diagnostico-site.php em ' . date('Y-m-d H:i'),
        '// NÃO coloque no git e NÃO deixe cópias com outra extensão (.bak, .txt).',
        '// Ao trocar a senha do banco no CyberPanel, troque DB_PASS aqui também',
        '// (ou rode o diagnostico-site.php de novo: ele regrava este arquivo).',
        '',
        "define('DB_HOST', " . var_export((string) $cred['DB_HOST'], true) . ');',
        "define('DB_NAME', " . var_export((string) $cred['DB_NAME'], true) . ');',
        "define('DB_USER', " . var_export((string) $cred['DB_USER'], true) . ');',
        "define('DB_PASS', " . var_export((string) $cred['DB_PASS'], true) . ');',
        '',
        '// Chave que assina os logins do painel. Trocar desloga todo mundo.',
        "define('JWT_SECRET', " . var_export((string) $jwt, true) . ');',
    ];
    if ($outros) {
        $l[] = '';
        foreach ($outros as $nome => $valor) $l[] = "define('" . $nome . "', " . var_export($valor, true) . ');';
    }
    $l[] = '';
    return implode("\n", $l);
}

// ── Estado atual dos arquivos ────────────────────────────────────────────
function dg_estado() {
    global $API, $CONFIG_NOVO_SHA, $CONFIG_ANTERIORES, $CREDENCIAIS;
    $e = [];
    $cfg = is_file($API . '/config.php') ? (string) @file_get_contents($API . '/config.php') : null;
    $e['cfg_sintaxe'] = $cfg === null ? 0 : dg_erro_sintaxe($cfg);
    if ($cfg === null)                                 $e['cfg'] = 'ausente';
    elseif (strpos($cfg, 'config.local.php') !== false) $e['cfg'] = 'novo';
    elseif (strpos($cfg, "define('DB_PASS'") !== false) $e['cfg'] = 'antigo';
    else                                                $e['cfg'] = 'desconhecido';
    $sha = $cfg === null ? '' : hash('sha256', $cfg);
    $e['cfg_atual'] = $sha === $CONFIG_NOVO_SHA;
    // Pode trocar por esta versão: ausente, antiga, com erro ou versão anterior conhecida.
    $e['cfg_trocavel'] = !$e['cfg_atual'] && ($cfg === null || $e['cfg'] === 'antigo' || $e['cfg_sintaxe'] > 0 || in_array($sha, $CONFIG_ANTERIORES, true));

    $local = $API . '/config.local.php';
    $e['local_existe'] = is_file($local);
    $e['local_sintaxe'] = 0;
    $e['local_inicio_ok'] = true;
    $e['vals'] = [];
    $e['ilegiveis'] = [];
    $e['fonte'] = null;
    if ($e['local_existe']) {
        $codigo = (string) @file_get_contents($local);
        $e['local_sintaxe'] = dg_erro_sintaxe($codigo);
        $e['local_inicio_ok'] = strncmp($codigo, '<?php', 5) === 0;
        list($e['vals'], $e['ilegiveis']) = dg_ler_defines($codigo);
        $e['fonte'] = 'local';
    } elseif ($e['cfg'] === 'antigo') {
        list($e['vals'], $e['ilegiveis']) = dg_ler_defines($cfg);
        $e['fonte'] = 'antigo';
    }
    $e['faltam'] = [];
    foreach ($CREDENCIAIS as $c) {
        if (!array_key_exists($c, $e['vals'])) $e['faltam'][] = $c;
    }
    return $e;
}

// ── Reparo (formulário) ──────────────────────────────────────────────────
$AVISO_FORM = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['acao'] ?? '') === 'reparar' && is_dir($API)) {
    $AVISO_FORM = (function () use ($API, $CONFIG_NOVO, $CONFIG_NOVO_SHA, $JWT_VAZADA, $LIMITE_TENTATIVAS) {
        if (dg_tentativas() >= $LIMITE_TENTATIVAS) {
            return 'Muitas tentativas com senha errada. Por segurança, apague o <code>diagnostico-site.php</code>, envie de novo e tente outra vez.';
        }
        $e = dg_estado();
        $v = $e['vals'];
        $nome    = trim((string) ($_POST['db_name'] ?? ''));
        $usuario = trim((string) ($_POST['db_user'] ?? ''));
        $senha   = (string) ($_POST['db_pass'] ?? '');
        $cred = [
            'DB_HOST' => isset($v['DB_HOST']) && $v['DB_HOST'] !== '' ? (string) $v['DB_HOST'] : 'localhost',
            'DB_NAME' => $nome !== '' ? $nome : (isset($v['DB_NAME']) ? (string) $v['DB_NAME'] : ''),
            'DB_USER' => $usuario !== '' ? $usuario : (isset($v['DB_USER']) ? (string) $v['DB_USER'] : ''),
            'DB_PASS' => $senha !== '' ? $senha : (isset($v['DB_PASS']) ? (string) $v['DB_PASS'] : ''),
        ];
        if ($cred['DB_NAME'] === '' || $cred['DB_USER'] === '' || $cred['DB_PASS'] === '') {
            return 'Preencha os campos pedidos.';
        }
        foreach (['DB_NAME' => 'nome do banco', 'DB_USER' => 'usuário do banco'] as $c => $rotulo) {
            if (!preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $cred[$c])) return 'O ' . $rotulo . ' tem caracteres inválidos.';
        }
        if (strlen($cred['DB_PASS']) > 200) return 'Senha longa demais.';

        list($pdo, $cod) = dg_conectar($cred['DB_HOST'], $cred['DB_NAME'], $cred['DB_USER'], $cred['DB_PASS']);
        if (!$pdo) {
            dg_soma_tentativa();
            sleep(2);
            return dg_explica_conexao($cod) . ($cod === 1045 ? ' Confira a senha e tente de novo.' : '');
        }
        try {
            $pdo->query('SELECT 1 FROM `users` LIMIT 1');
            $pdo->query('SELECT 1 FROM `downloads` LIMIT 1');
        } catch (Throwable $x) {
            return 'Conectou, mas esse banco não tem as tabelas do site (<code>users</code> e <code>downloads</code>). Confira o nome do banco no CyberPanel → Database → List Databases.';
        }

        $gravados = [];
        $jwt_nova = false;
        // config.local.php: só regrava se estiver faltando, com erro, com senha errada ou chave ruim.
        $local_ok = $e['local_existe'] && $e['local_sintaxe'] === 0 && !$e['faltam']
            && $e['vals']['DB_PASS'] === $cred['DB_PASS'] && $e['vals']['DB_NAME'] === $cred['DB_NAME'] && $e['vals']['DB_USER'] === $cred['DB_USER']
            && isset($e['vals']['JWT_SECRET']) && dg_chave_valida($e['vals']['JWT_SECRET'], $JWT_VAZADA);
        $perdidos = [];
        if (!$local_ok) {
            if ($e['fonte'] === 'local' && isset($v['JWT_SECRET']) && dg_chave_valida($v['JWT_SECRET'], $JWT_VAZADA)) {
                $jwt = (string) $v['JWT_SECRET'];
            } else {
                $jwt = base64_encode(random_bytes(48));
                $jwt_nova = true;
            }
            $outros = [];
            if ($e['fonte'] === 'local') {
                foreach ($v as $n => $valor) {
                    if (!in_array($n, ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'JWT_SECRET', 'ALLOW_SETUP'], true)) $outros[$n] = $valor;
                }
                foreach ($e['ilegiveis'] as $n => $linha) {
                    if (!in_array($n, ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS', 'JWT_SECRET', 'ALLOW_SETUP'], true)) $perdidos[] = $n;
                }
            }
            $conteudo = dg_monta_local($cred, $jwt, $outros);
            if (dg_erro_sintaxe($conteudo) > 0) return 'Erro interno ao montar o arquivo. Nada foi alterado.';
            if (!dg_grava($API . '/config.local.php', $conteudo)) {
                return 'Sem permissão para gravar na pasta <code>api/</code>. Nada foi alterado. Confira as permissões no File Manager.';
            }
            $gravados[] = 'local';
        }
        // config.php: troca pela versão nova se estiver ausente, antigo, com erro ou desatualizado.
        if ($e['cfg_trocavel'] && hash('sha256', $CONFIG_NOVO) === $CONFIG_NOVO_SHA && PHP_VERSION_ID >= 70100) {
            if (!dg_grava($API . '/config.php', $CONFIG_NOVO)) {
                return 'Gravei o <code>api/config.local.php</code>, mas não consegui trocar o <code>api/config.php</code>. Confira as permissões da pasta <code>api/</code> e envie esta página de novo.';
            }
            $gravados[] = 'cfg';
        }
        dg_zera_tentativas();
        $q = 'reparado=' . implode(',', $gravados ?: ['nada']) . ($jwt_nova ? '&jwt=nova' : '') . ($perdidos ? '&perdidos=' . rawurlencode(implode(',', $perdidos)) : '');
        header('Location: ' . basename(__FILE__) . '?' . $q, true, 303);
        exit;
    })();
}

// ── Diagnóstico ──────────────────────────────────────────────────────────
$ITENS = [];   // [tipo, html]
function dg_item($tipo, $html) { global $ITENS; $ITENS[] = [$tipo, $html]; }

$problema = null;     // [título, o que fazer (html)]
$form = null;         // ['nome' => bool, 'usuario' => bool, 'senha' => bool, 'botao' => texto]
$tudo_ok = false;

if (!is_dir($API) || !is_file($API . '/auth.php')) {
    $problema = ['Esta página está na pasta errada',
        'Ela precisa ficar na <code>public_html</code>, junto das pastas <code>api</code> e <code>imagens</code>. Apague este arquivo daqui, envie para a <code>public_html</code> e abra de novo.'];
} else {
    // 1. PHP
    $pdo_ok = class_exists('PDO') && in_array('mysql', PDO::getAvailableDrivers(), true);
    dg_item(PHP_VERSION_ID >= 70100 ? 'ok' : 'erro', 'PHP ' . dg_h(PHP_VERSION) . (PHP_VERSION_ID >= 70100 ? '' : ' — antigo demais para o site (precisa 7.1 ou mais novo).'));
    if (!$pdo_ok) {
        dg_item('erro', 'O PHP do site está sem o módulo do MySQL (<code>pdo_mysql</code>).');
        $problema = ['O PHP do site está sem o módulo do banco de dados',
            'Se você mudou a versão do PHP do site no CyberPanel, volte para a anterior. Ou instale a extensão <code>pdo_mysql</code> (mysqlnd) para a versão em uso, pelo CyberPanel. Depois recarregue esta página.'];
    }

    // 2. Arquivos da API sem erro de digitação
    $e = dg_estado();
    $quebrados = [];
    foreach ($ARQUIVOS_API as $f) {
        $p = $API . '/' . $f;
        if (!is_file($p)) {
            if ($f !== 'config.local.php') dg_item('erro', 'Falta o arquivo <code>api/' . $f . '</code>.');
            continue;
        }
        $linha = $f === 'config.local.php' ? $e['local_sintaxe'] : ($f === 'config.php' ? $e['cfg_sintaxe'] : dg_erro_sintaxe(@file_get_contents($p)));
        if ($linha > 0) {
            $quebrados[$f] = $linha;
            dg_item('erro', '<code>api/' . $f . '</code> tem <strong>erro de digitação na linha ' . (int) $linha . '</strong>'
                . ($f === 'config.local.php' ? ' (quase sempre uma aspa a mais ou a menos na senha).' : '.'));
        }
    }
    if (!$quebrados) dg_item('ok', 'Arquivos da API sem erro de digitação.');
    if (!$e['local_inicio_ok']) dg_item('aviso', '<code>api/config.local.php</code> tem algo antes de <code>&lt;?php</code> (espaço ou linha em branco). Isso pode estragar as respostas da API.');

    // 3. Configuração
    if ($e['cfg'] === 'novo') {
        dg_item('ok', '<code>api/config.php</code> é a versão nova (senhas fora do código)' . ($e['cfg_atual'] ? '.' : '; há uma versão mais nova, que mostra o arquivo e a linha quando dá erro.'));
    } elseif ($e['cfg'] === 'antigo') {
        dg_item('perigo', '<code>api/config.php</code> ainda é a <strong>versão antiga</strong>: a senha do banco fica dentro dele e a chave de login é a que está pública no GitHub. Qualquer pessoa pode forjar um login de administrador.');
    } elseif ($e['cfg'] === 'ausente') {
        dg_item('erro', 'Falta o arquivo <code>api/config.php</code>.');
    } else {
        dg_item('aviso', '<code>api/config.php</code> está diferente das versões que conheço. Não vou mexer nele.');
    }
    if ($e['cfg'] !== 'antigo') {
        if (!$e['local_existe'])           dg_item('erro', 'Falta o <code>api/config.local.php</code> (é onde ficam a senha do banco e a chave de login).');
        elseif ($e['local_sintaxe'] === 0) dg_item('ok', '<code>api/config.local.php</code> existe e está sem erro de digitação.');
    }

    // 4. Banco de dados
    $pdo = null;
    $cod = null;
    $sem_credenciais = $e['faltam'] ? true : false;
    if ($pdo_ok && !$sem_credenciais) {
        list($pdo, $cod) = dg_conectar($e['vals']['DB_HOST'], $e['vals']['DB_NAME'], $e['vals']['DB_USER'], $e['vals']['DB_PASS']);
        dg_item($pdo ? 'ok' : 'erro', $pdo ? 'Conectou ao banco de dados com a senha do arquivo de configuração.' : dg_explica_conexao($cod));
    } elseif ($pdo_ok && ($e['local_existe'] || $e['cfg'] === 'antigo')) {
        dg_item('erro', 'Não deu para ler ' . (count($e['faltam']) === 1 ? 'o valor' : 'os valores') . ' de <code>' . implode('</code>, <code>', $e['faltam']) . '</code> no arquivo de configuração.');
    }
    $tab_problemas = [];
    $contagem = [];
    $admins = null;
    if ($pdo) {
        list($tab_problemas, $contagem) = dg_tabelas($pdo, $TABELAS);
        if ($tab_problemas) {
            foreach ($tab_problemas as $tp) dg_item('erro', 'No banco, ' . $tp . '.');
        } else {
            dg_item('ok', 'Tabelas do site no lugar: ' . (int) $contagem['downloads'] . ' download(s) e ' . (int) $contagem['users'] . ' usuário(s) cadastrados.');
            try {
                $admins = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE active = 1 AND role = 'admin'")->fetchColumn();
                dg_item($admins > 0 ? 'ok' : 'aviso', $admins > 0 ? $admins . ' usuário(s) administrador(es) ativo(s).' : 'Nenhum usuário administrador ativo: ninguém consegue entrar no Admin.');
            } catch (Throwable $x) { /* coluna role ausente: já apontado acima */ }
        }
    }

    // 5. Chave de login
    $jwt_ok = true;
    if ($e['cfg'] === 'novo' && $e['local_existe'] && $e['local_sintaxe'] === 0) {
        $jwt_ok = isset($e['vals']['JWT_SECRET']) && dg_chave_valida($e['vals']['JWT_SECRET'], $JWT_VAZADA);
        dg_item($jwt_ok ? 'ok' : 'erro', $jwt_ok ? 'Chave de login (JWT_SECRET) válida.' : 'A chave de login (<code>JWT_SECRET</code>) está ausente, curta, de exemplo ou é a antiga que vazou: o login falha.');
    }

    // 6. Teste real: o que o navegador recebe
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $api_dl = [null, ''];
    $api_login = [null, ''];
    if (preg_match('/^((www\.)?netecia\.com\.br|localhost|127\.0\.0\.1)(:\d+)?$/i', $host)) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $base = ($https ? 'https' : 'http') . '://' . $host;
        $api_dl = dg_le_api(dg_http('GET', $base . '/api/downloads.php'), 'A lista de downloads', function ($st, $j) {
            return $st === 200 && isset($j['data']) && is_array($j['data']) ? 'A lista de downloads respondeu normalmente (' . count($j['data']) . ' item(ns) visíveis).' : false;
        });
        $api_login = dg_le_api(dg_http('POST', $base . '/api/auth.php', json_encode(['username' => 'diagnostico-' . bin2hex(random_bytes(4)), 'password' => bin2hex(random_bytes(8))])), 'O login', function ($st, $j) {
            return $st === 401 && isset($j['error']) ? 'O login respondeu normalmente (testei com um usuário que não existe e ele recusou, como deve).' : false;
        });
        foreach ([$api_dl, $api_login] as $r) dg_item($r[0] === null ? 'info' : ($r[0] ? 'ok' : 'erro'), $r[1]);
    }
    $api_ok = $api_dl[0] !== false && $api_login[0] !== false;

    // ── Veredito: a causa mais provável primeiro ──
    $quebrado_local = isset($quebrados['config.local.php']);
    $outros_quebrados = array_diff(array_keys($quebrados), ['config.local.php', 'config.php']);
    $pedir = ['nome' => false, 'usuario' => false, 'senha' => false];
    foreach (['DB_NAME' => 'nome', 'DB_USER' => 'usuario', 'DB_PASS' => 'senha'] as $c => $campo) {
        if (in_array($c, $e['faltam'], true)) $pedir[$campo] = true;
    }
    if ($problema) {
        // já definido (PHP sem pdo_mysql)
    } elseif ($outros_quebrados) {
        $lista = implode(', ', array_map(function ($f) { return '<code>api/' . $f . '</code>'; }, $outros_quebrados));
        $problema = ['Arquivo da API com erro de digitação',
            $lista . ' está com erro. Se você editou esse arquivo no File Manager, desfaça a edição; se não, envie de novo a versão do último pacote de atualização. Depois recarregue esta página.'];
    } elseif ($quebrado_local || ($e['cfg'] !== 'antigo' && !$e['local_existe']) || in_array($cod, [1045, 1044, 1049], true) || $sem_credenciais || isset($quebrados['config.php']) || $e['cfg'] === 'ausente') {
        if ($cod === 1045) $pedir['senha'] = true;
        if ($cod === 1044 || $cod === 1049) { $pedir['nome'] = true; $pedir['usuario'] = true; $pedir['senha'] = true; }
        if ($quebrado_local && !$pedir['senha'] && !$pedir['nome'] && !$pedir['usuario'] && !$pdo) $pedir['senha'] = true;
        if ($quebrado_local) {
            $titulo = 'Achei: o api/config.local.php está com erro de digitação';
            $texto  = 'Esse arquivo guarda a senha do banco. Com o erro, toda a API para — por isso o login e os downloads falham juntos. '
                    . 'Provavelmente aconteceu ao trocar a senha no arquivo depois de mudá-la no CyberPanel.';
        } elseif (isset($quebrados['config.php'])) {
            $titulo = 'Achei: o api/config.php está com erro de digitação';
            $texto  = ($e['cfg'] === 'antigo' ? 'Nessa versão antiga, é ele que guarda a senha do banco. ' : '')
                    . 'Com o erro, toda a API para — por isso o login e os downloads falham juntos.';
        } elseif ($cod === 1045) {
            $titulo = 'Achei: a senha do banco no arquivo não é a do CyberPanel';
            $texto  = 'A senha do banco foi trocada no CyberPanel, mas o arquivo de configuração do site continua com a antiga. Sem banco, o login e os downloads param juntos.';
        } elseif ($e['cfg'] !== 'antigo' && !$e['local_existe']) {
            $titulo = 'Achei: falta o arquivo com a senha do banco';
            $texto  = 'O <code>api/config.php</code> novo lê a senha do banco do <code>api/config.local.php</code>, e esse arquivo não existe.';
        } else {
            $titulo = 'Achei: a configuração do banco está incompleta';
            $texto  = $cod ? dg_explica_conexao($cod) : 'Não deu para ler os dados do banco no arquivo de configuração.';
        }
        $problema = [$titulo, $texto . ' Para corrigir, preencha abaixo: eu testo a conexão e só gravo se der certo.'];
        $form = $pedir;
        $form['botao'] = 'Testar e corrigir';
    } elseif ($pdo_ok && $cod && in_array($cod, [2002, 2003, 2006, 2013, 1040], true)) {
        $problema = ['O banco de dados está fora do ar',
            dg_explica_conexao($cod) . ' No CyberPanel, reinicie o MySQL/MariaDB (ou reinicie o servidor). Se não voltar, veja se o disco do servidor está cheio. Depois recarregue esta página.'];
    } elseif ($pdo_ok && $cod) {
        $problema = ['Não consegui conectar ao banco', dg_explica_conexao($cod) . ' Recarregue a página; se continuar, me mande um print desta tela.'];
    } elseif ($tab_problemas) {
        $problema = ['O banco conecta, mas está sem as tabelas do site',
            'Se você recriou o banco ou mudou o nome dele, o arquivo de configuração pode estar apontando para o banco errado: informe abaixo o nome e o usuário certos (CyberPanel → Database → List Databases). Se o banco foi apagado, restaure o backup.'];
        $form = ['nome' => true, 'usuario' => true, 'senha' => true, 'botao' => 'Testar e corrigir'];
    } elseif (!$jwt_ok || $e['cfg'] === 'antigo') {
        $problema = [$e['cfg'] === 'antigo' ? 'O site funciona, mas a configuração antiga é insegura' : 'A chave de login está inválida',
            ($e['cfg'] === 'antigo'
                ? 'O banco está OK. Clique abaixo para tirar a senha do <code>api/config.php</code> e gerar uma chave de login nova (todos vão precisar entrar de novo no painel).'
                : 'Clique abaixo para gerar uma chave de login nova (todos vão precisar entrar de novo no painel).')];
        $form = ['nome' => false, 'usuario' => false, 'senha' => false, 'botao' => 'Corrigir agora'];
    } elseif (!$api_ok) {
        $problema = ['A configuração e o banco estão OK, mas a API ainda falha',
            ($e['cfg_trocavel'] ? 'Clique abaixo para atualizar o <code>api/config.php</code>: a versão nova mostra o arquivo e a linha do erro. Depois me mande um print desta página.'
                                : 'Me mande um print desta página.')];
        if ($e['cfg_trocavel']) $form = ['nome' => false, 'usuario' => false, 'senha' => false, 'botao' => 'Atualizar o config.php'];
    } else {
        $tudo_ok = true;
    }
}

// Resultado de um reparo que acabou de rodar
$reparo = [];
if (isset($_GET['reparado'])) {
    $g = explode(',', (string) $_GET['reparado']);
    if (in_array('local', $g, true)) $reparo[] = 'Regravei o <code>api/config.local.php</code> com a senha que funcionou.';
    if (in_array('cfg', $g, true))   $reparo[] = 'Atualizei o <code>api/config.php</code> para a versão nova.';
    if (isset($_GET['jwt']))         $reparo[] = 'Gerei uma chave de login nova: todo mundo precisa entrar de novo no painel (é o esperado).';
    if (!empty($_GET['perdidos']))   $reparo[] = 'Não consegui manter estas linhas do arquivo antigo: <code>' . dg_h($_GET['perdidos']) . '</code>. Se elas forem necessárias, me avise.';
    if (in_array('nada', $g, true))  $reparo[] = 'Nada precisou ser gravado.';
}

// Tudo certo: a página se apaga
$apagou = false;
if ($tudo_ok) {
    dg_zera_tentativas();
    $apagou = @unlink(__FILE__);
}

// ── Página ───────────────────────────────────────────────────────────────
$cor = $tudo_ok ? '#1e7d32' : '#b3261e';
$titulo = $tudo_ok ? '✅ O site está funcionando' : '❌ ' . ($problema ? $problema[0] : 'Diagnóstico');
?><!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>Diagnóstico do site</title>
<style>
  body{font:16px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif;max-width:780px;margin:32px auto;padding:0 16px;color:#1f1f1f;background:#fff}
  h1{color:<?= $cor ?>;font-size:1.4rem;line-height:1.3;margin:0 0 6px}
  .sub{color:#666;margin:0 0 20px;font-size:.92rem}
  .caixa{border-radius:10px;padding:14px 18px;margin:14px 0}
  .fazer{background:#fdecea;border:1px solid #f5c2c0}
  .feito{background:#e8f5e9;border:1px solid #b7dfb9}
  .perigo{background:#fff3e0;border:1px solid #ffcc80}
  ul.lista{list-style:none;padding:0;margin:8px 0}
  ul.lista li{padding:7px 0;border-bottom:1px solid #eee}
  code{background:#f2f2f2;padding:1px 5px;border-radius:4px;font-size:.9em}
  form{margin-top:12px}
  label{display:block;font-weight:600;margin:12px 0 4px}
  input[type=text],input[type=password]{width:100%;max-width:420px;box-sizing:border-box;padding:10px 12px;font-size:16px;border:1px solid #bbb;border-radius:8px}
  button{margin-top:14px;padding:11px 20px;font-size:16px;font-weight:700;color:#fff;background:#b3261e;border:0;border-radius:8px;cursor:pointer}
  .dica{color:#555;font-size:.9rem;margin:4px 0 0}
  .rodape{color:#777;font-size:.85rem;margin-top:26px}
</style></head><body>
<h1><?= dg_h($titulo) ?></h1>
<p class="sub">Esta página não mostra senhas. <?= $tudo_ok ? '' : 'Ela se apaga sozinha quando estiver tudo certo.' ?></p>

<?php if ($reparo): ?>
<div class="caixa feito"><strong>Reparo aplicado:</strong><ul><?php foreach ($reparo as $r) echo '<li>' . $r . '</li>'; ?></ul></div>
<?php endif; ?>

<?php if ($tudo_ok): ?>
<div class="caixa feito">
  <p style="margin:0 0 8px"><strong>Login e downloads estão respondendo.</strong> Teste agora: abra a Área Restrita e a página de downloads e aperte <strong>Ctrl+F5</strong>.</p>
  <p style="margin:0"><?= $apagou ? 'Esta página já se apagou do servidor.' : 'Apague o arquivo <code>diagnostico-site.php</code> pelo File Manager.' ?></p>
</div>
<?php elseif ($problema): ?>
<div class="caixa fazer"><strong>O que fazer:</strong> <?= $problema[1] ?>
<?php if ($AVISO_FORM): ?><p style="margin:10px 0 0;color:#b3261e"><strong>Não corrigi:</strong> <?= $AVISO_FORM ?></p><?php endif; ?>
<?php if ($form): ?>
  <form method="post" autocomplete="off">
    <input type="hidden" name="acao" value="reparar">
    <?php if ($form['nome']): ?>
      <label for="db_name">Nome do banco de dados</label>
      <input type="text" id="db_name" name="db_name" required spellcheck="false" autocapitalize="off">
    <?php endif; ?>
    <?php if ($form['usuario']): ?>
      <label for="db_user">Usuário do banco de dados</label>
      <input type="text" id="db_user" name="db_user" required spellcheck="false" autocapitalize="off">
    <?php endif; ?>
    <?php if ($form['nome'] || $form['usuario']): ?>
      <p class="dica">Os dois aparecem no CyberPanel → Database → List Databases → escolha o site.</p>
    <?php endif; ?>
    <?php if ($form['senha']): ?>
      <label for="db_pass">Senha do banco de dados</label>
      <input type="password" id="db_pass" name="db_pass" required autocomplete="new-password">
      <p class="dica">É a senha definida no CyberPanel → Database → List Databases → escolha o site → Change Password.
        Se não lembra, defina uma nova lá e digite a mesma aqui.</p>
    <?php endif; ?>
    <button type="submit"><?= dg_h($form['botao']) ?></button>
  </form>
<?php endif; ?>
</div>
<?php endif; ?>

<?php foreach ($ITENS as $it) if ($it[0] === 'perigo') echo '<div class="caixa perigo">🚨 ' . $it[1] . '</div>'; ?>

<?php if ($ITENS): ?>
<h2 style="font-size:1.05rem;margin-top:24px">O que conferi</h2>
<ul class="lista">
<?php $icone = ['ok' => '✅', 'erro' => '❌', 'aviso' => '⚠️', 'info' => 'ℹ️'];
foreach ($ITENS as $it) if ($it[0] !== 'perigo') echo '<li>' . $icone[$it[0]] . ' ' . $it[1] . '</li>'; ?>
</ul>
<?php endif; ?>

<p class="rodape"><?= $tudo_ok ? '' : 'Se desistir, apague o arquivo <code>diagnostico-site.php</code> pelo File Manager.' ?></p>
</body></html>
