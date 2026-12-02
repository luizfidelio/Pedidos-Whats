<?php
// ══════════════════════════════════════════════════════════════════════
//  netecia.com.br — FINALIZA A ATUALIZAÇÃO  (uso único: se apaga no fim)
//
//  Depois de extrair o pacote na public_html, abra no navegador:
//      https://netecia.com.br/finalizar-atualizacao.php
//
//  1. Confere, arquivo por arquivo (SHA-256), se o pacote foi gravado.
//     Se o gerenciador de arquivos não sobrescreveu algum, reextrai o .zip.
//  2. Cria api/config.local.php com as credenciais ATUAIS do banco e uma
//     chave de login (JWT) NOVA, gerada aqui no servidor.
//  3. Ativa o novo api/config.php (que não tem mais senhas no código).
//  4. Apaga os scripts de instalação, o .zip e a si mesmo.
//
//  Nunca exibe senha nem usuário do banco. Se algo falhar, para ANTES de
//  trocar o config: o site continua funcionando como estava.
//
//  Modelo do repositório: deploy/finalizar-atualizacao.php
//  O manifesto abaixo é preenchido por deploy/gerar-pacote.py.
//  Pacote: __COMMIT__ (servidor estava em __BASE__) · gerado em __GERADO_EM__
// ══════════════════════════════════════════════════════════════════════

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$MANIFESTO = [
/*__MANIFESTO__*/
];
// SHA-256 da chave JWT antiga, que vazou no repositório público: recusada.
$JWT_VAZADA = 'c5f0f0af3eea8b87d54605d0a1e5fdb99d9fa8a87d204c0cf76fdb05cff944fc';
// Senhas de instalação que já estiveram no código público (o gerador preenche
// a partir do histórico do setup.php; o modelo no git fica sem elas).
$SENHAS_PADRAO = [/*__SENHAS_PADRAO__*/];

$RAIZ = __DIR__;
$API  = $RAIZ . '/api';
$LOG  = [];

function passo($tipo, $html) { global $LOG; $LOG[] = [$tipo, $html]; }
function h($texto) { return htmlspecialchars((string) $texto, ENT_QUOTES, 'UTF-8'); }

function fim($titulo, $erro = null) {
    global $LOG;
    $cor = $erro ? '#b3261e' : '#1e7d32';
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>Atualização do site</title>'
       . '<style>body{font:16px/1.55 system-ui,sans-serif;max-width:760px;margin:40px auto;padding:0 16px;color:#222}'
       . 'h1{color:' . $cor . ';font-size:1.45rem}li{margin:.35rem 0}code{background:#f2f2f2;padding:1px 5px;border-radius:4px}'
       . '.erro{background:#fdecea;border:1px solid #f5c2c0;padding:12px 16px;border-radius:8px;margin:12px 0}</style></head><body>';
    echo '<h1>' . h($titulo) . '</h1>';
    foreach ($LOG as $l) {
        if ($l[0] === 'perigo') echo '<div class="erro">🚨 ' . $l[1] . '</div>';
    }
    $icone = ['ok' => '✅ ', 'aviso' => '⚠️ ', 'info' => 'ℹ️ '];
    if ($LOG) {
        echo '<ul>';
        foreach ($LOG as $l) {
            if ($l[0] !== 'perigo') echo '<li>' . $icone[$l[0]] . $l[1] . '</li>';
        }
        echo '</ul>';
    }
    if ($erro) {
        echo '<div class="erro"><strong>O que fazer:</strong> ' . $erro . '</div>'
           . '<p>A configuração do site não foi trocada: ele continua funcionando como antes.</p>';
    } else {
        echo '<p><strong>Agora:</strong></p><ol>'
           . '<li>Abra <a href="/">a home</a> e <a href="/suporte/">a Central (/suporte)</a>. No painel, entre de novo: todos foram deslogados (é o esperado).</li>'
           . '<li><strong>Troque a senha do banco</strong>: CyberPanel → Database → List Databases → Change Password. '
           . 'Logo depois, no File Manager, edite <code>api/config.local.php</code> e troque só o valor de <code>DB_PASS</code>.</li>'
           . '<li>Troque a senha da caixa de e-mail <code>site@netecia.com.br</code>: ela também estava no código público.</li>'
           . '<li>O formulário <code>formularios/envio_voip.php</code> ficou desligado de propósito (a senha do e-mail estava no código público). Nenhuma página do site o usa.</li>'
           . '</ol>';
    }
    echo '</body></html>';
    exit;
}

function divergentes(array $manifesto, $raiz) {
    $ruins = [];
    foreach ($manifesto as $rel => $hash) {
        $f = $raiz . '/' . $rel;
        if ($rel === 'api/config.novo.php' && !is_file($f)) {
            $f = $raiz . '/api/config.php';   // já foi ativado numa execução anterior
        }
        if (!is_file($f) || !hash_equals($hash, (string) hash_file('sha256', $f))) $ruins[] = $rel;
    }
    return $ruins;
}

function chave_valida($chave, $vazada) {
    $chave = (string) $chave;
    return strlen($chave) >= 32
        && stripos($chave, 'TROQUE') !== 0
        && !hash_equals($vazada, hash('sha256', $chave));
}

function conectar($host, $nome, $usuario, $senha) {
    try {
        return new PDO('mysql:host=' . $host . ';dbname=' . $nome . ';charset=utf8mb4', $usuario, $senha,
                       [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
    } catch (Throwable $e) {
        error_log('[finalizar-atualizacao] conexão ao banco falhou: ' . $e->getMessage());
        return null;
    }
}

// ── 0. O script precisa estar na raiz do site ───────────────────────────
foreach (['api/nodes.php', 'api/auth.php', 'imagens', 'css'] as $p) {
    if (!file_exists($RAIZ . '/' . $p)) {
        fim('Atualização NÃO concluída',
            'Este script não está na pasta raiz do site (não achei <code>' . h($p) . '</code>). '
          . 'Apague a subpasta que a extração criou e extraia o .zip direto dentro da <code>public_html</code>. Depois abra este link de novo.');
    }
}

// ── 1. Todos os arquivos do pacote foram gravados? ───────────────────────
$zips  = glob($RAIZ . '/atualizacao-netecia*.zip') ?: [];
$ruins = divergentes($MANIFESTO, $RAIZ);
if ($ruins && $zips && class_exists('ZipArchive')) {
    usort($zips, function ($a, $b) { return filemtime($b) - filemtime($a); });   // o mais novo
    $z = new ZipArchive();
    if ($z->open($zips[0]) === true) {
        $z->extractTo($RAIZ, $ruins);
        $z->close();
        passo('info', 'A extração não gravou ' . count($ruins) . ' arquivo(s) do pacote; reextraí do .zip.');
        $ruins = divergentes($MANIFESTO, $RAIZ);
    }
}
if ($ruins) {
    $lista = '';
    foreach ($ruins as $r) $lista .= '<li><code>' . h($r) . '</code></li>';
    fim('Atualização NÃO concluída',
        'Estes arquivos não estão na versão do pacote:<ul>' . $lista . '</ul>'
      . 'No File Manager, apague-os e extraia o .zip de novo (ou envie esses arquivos substituindo os atuais). Depois abra este link outra vez.');
}
passo('ok', count($MANIFESTO) . ' arquivos do pacote conferidos.');

// ── 2. Credenciais fora do código: api/config.local.php ─────────────────
$LOCAL = $API . '/config.local.php';
$CONST = ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'];
if (is_file($LOCAL)) {
    require $LOCAL;
    foreach ($CONST as $c) {
        if (!defined($c)) fim('Atualização NÃO concluída', 'O <code>api/config.local.php</code> já existe, mas não define <code>' . $c . '</code>. Corrija o arquivo e abra este link de novo.');
    }
    if (!defined('JWT_SECRET') || !chave_valida(JWT_SECRET, $JWT_VAZADA)) {
        fim('Atualização NÃO concluída',
            'O <code>api/config.local.php</code> já existe, mas a <code>JWT_SECRET</code> está ausente, curta, de exemplo ou é a chave antiga que vazou. '
          . 'Troque o valor por uma chave nova (no navegador: F12 → Console → <code>btoa(String.fromCharCode(...crypto.getRandomValues(new Uint8Array(48))))</code>) e abra este link de novo.');
    }
    $pdo = conectar(DB_HOST, DB_NAME, DB_USER, DB_PASS);
    if (!$pdo) {
        fim('Atualização NÃO concluída', 'Não consegui conectar ao banco com os dados do <code>api/config.local.php</code>. Confira banco, usuário e senha e abra este link de novo.');
    }
    passo('ok', '<code>api/config.local.php</code> já existia e está válido.');
} else {
    $velho = $API . '/config.php';
    $fonte = is_file($velho) ? (string) file_get_contents($velho) : '';
    if (strpos($fonte, "define('DB_PASS'") === false) {
        fim('Atualização NÃO concluída',
            'Não existe <code>api/config.local.php</code> e o <code>api/config.php</code> atual não tem as credenciais do banco. '
          . 'Crie o <code>api/config.local.php</code> com os dados do banco (veja as instruções que vieram com o pacote) e abra este link de novo.');
    }
    require $velho;   // config ANTIGO: lido só para pegar as credenciais atuais do banco
    foreach ($CONST as $c) {
        if (!defined($c)) fim('Atualização NÃO concluída', 'Não achei <code>' . $c . '</code> no <code>api/config.php</code> atual.');
    }
    $pdo = conectar(DB_HOST, DB_NAME, DB_USER, DB_PASS);
    if (!$pdo) {
        fim('Atualização NÃO concluída', 'Não consegui conectar ao banco com as credenciais do <code>api/config.php</code> atual (o site provavelmente já está com problema de banco). Resolva a conexão e abra este link de novo.');
    }
    $conteudo = implode("\n", [
        '<?php',
        '// Credenciais do site — criado por finalizar-atualizacao.php em ' . date('Y-m-d H:i'),
        '// NÃO coloque no git e NÃO deixe cópias com outra extensão (.bak, .txt).',
        '// Ao trocar a senha do banco no CyberPanel, atualize DB_PASS aqui.',
        '',
        "define('DB_HOST', " . var_export(DB_HOST, true) . ');',
        "define('DB_NAME', " . var_export(DB_NAME, true) . ');',
        "define('DB_USER', " . var_export(DB_USER, true) . ');',
        "define('DB_PASS', " . var_export(DB_PASS, true) . ');',
        '',
        '// Chave que assina os logins do painel (gerada no servidor). Trocar desloga todos.',
        "define('JWT_SECRET', " . var_export(base64_encode(random_bytes(48)), true) . ');',
        '',
    ]);
    $tmp = $API . '/config.local.' . bin2hex(random_bytes(6)) . '.tmp.php';   // .php: nunca servido como texto
    if (@file_put_contents($tmp, $conteudo, LOCK_EX) === false) {
        fim('Atualização NÃO concluída', 'Sem permissão para criar arquivos na pasta <code>api/</code>. Verifique as permissões no File Manager e abra este link de novo.');
    }
    if (!@rename($tmp, $LOCAL)) {
        @unlink($tmp);
        fim('Atualização NÃO concluída', 'Não consegui gravar <code>api/config.local.php</code>. Verifique as permissões da pasta <code>api/</code> e abra este link de novo.');
    }
    passo('ok', '<code>api/config.local.php</code> criado com as credenciais atuais do banco e uma chave de login nova, gerada aqui no servidor (não aparece em lugar nenhum).');
}

// ── 3. Ativa o novo api/config.php ───────────────────────────────────────
$NOVO = $API . '/config.novo.php';
if (is_file($NOVO) && !@rename($NOVO, $API . '/config.php')) {
    fim('Atualização NÃO concluída', 'Não consegui substituir o <code>api/config.php</code>. No File Manager, renomeie <code>api/config.novo.php</code> para <code>api/config.php</code> (substituindo o atual).');
}
if (strpos((string) file_get_contents($API . '/config.php'), 'config.local.php') === false) {
    fim('Atualização NÃO concluída', 'O <code>api/config.php</code> não é a versão nova. Extraia o pacote de novo e abra este link outra vez.');
}
if (function_exists('opcache_invalidate')) {
    foreach (array_merge(['api/config.php'], array_keys($MANIFESTO)) as $rel) {
        if (substr($rel, -4) === '.php') @opcache_invalidate($RAIZ . '/' . $rel, true);
    }
}
passo('ok', 'Novo <code>api/config.php</code> ativado: as senhas não ficam mais no código.');

// ── 4. Avisos ────────────────────────────────────────────────────────────
//    a) Usuário do painel com a senha padrão da instalação (pública no GitHub)?
$fracos = null;
if ($SENHAS_PADRAO) {
    try {
        $fracos = [];
        foreach ($pdo->query('SELECT username, password_hash FROM users WHERE active = 1') as $u) {
            foreach ($SENHAS_PADRAO as $sp) {
                if (password_verify($sp, (string) $u['password_hash'])) {
                    $fracos[] = '<code>' . h((string) $u['username']) . '</code>';
                    break;
                }
            }
        }
    } catch (Throwable $e) { $fracos = null; }
}
if ($fracos) {
    passo('perigo', '<strong>URGENTE:</strong> ' . implode(', ', $fracos) . ' ainda entra no painel com a senha padrão da instalação, '
        . 'que está publicada no GitHub. Qualquer pessoa pode entrar e trocar os links de download da Central. '
        . '<strong>Troque agora</strong>: painel → Usuários.');
} elseif ($fracos === []) {
    passo('ok', 'Nenhum usuário do painel usa a senha padrão da instalação.');
} else {
    passo('info', 'Não consegui conferir as senhas do painel: se o <code>admin</code> ainda usa a senha da instalação, troque.');
}

//    b) netecia.com.br/suporte agora é a Central (antes era link de download)
$outros = array_diff(scandir($RAIZ . '/suporte') ?: [], ['.', '..', 'index.html']);
if ($outros) {
    passo('aviso', 'A pasta <code>suporte/</code> já tinha outros arquivos (' . h(implode(', ', array_slice($outros, 0, 5)))
        . (count($outros) > 5 ? ', …' : '') . '). Antes, <code>netecia.com.br/suporte</code> abria/baixava isso; agora abre a Central.');
}
if (is_file($RAIZ . '/.htaccess') && stripos((string) file_get_contents($RAIZ . '/.htaccess'), 'suporte') !== false) {
    passo('aviso', 'O <code>.htaccess</code> tem alguma regra com "suporte": confira se <code>netecia.com.br/suporte</code> abre a Central e não um download.');
}
$apontam = [];
foreach (['hub_nodes' => 'title', 'adm_links' => 'label', 'downloads' => 'title'] as $tabela => $coluna) {
    try {
        foreach ($pdo->query("SELECT $coluna AS nome, url FROM $tabela WHERE url LIKE '%suporte%'") as $l) {
            if (preg_match('#^(https?://(www\.)?netecia\.com\.br)?/suporte/?([?\#].*)?$#i', trim((string) $l['url']))) {
                $apontam[] = h((string) $l['nome']) . ' <small>(' . $tabela . ')</small>';
            }
        }
    } catch (Throwable $e) { /* tabela não existe: ignora */ }
}
if ($apontam) {
    passo('aviso', 'Estes links no painel apontam para <code>netecia.com.br/suporte</code>, que agora abre a Central (não baixa mais nada): '
        . implode(', ', $apontam) . '. Se eram downloads, troque a URL no painel.');
}

// ── 5. Limpeza ───────────────────────────────────────────────────────────
foreach (['api/setup.php', 'api/migrate-downloads.php'] as $s) {
    if (is_file($RAIZ . '/' . $s)) {
        if (@unlink($RAIZ . '/' . $s)) passo('ok', 'Apaguei <code>' . $s . '</code> (script de instalação; o próprio código pedia para apagar depois de usar).');
        else passo('info', 'Apague <code>' . $s . '</code> pelo File Manager.');
    }
}
foreach ($zips as $zip) {
    if (@unlink($zip)) passo('ok', 'Apaguei o pacote <code>' . h(basename($zip)) . '</code>.');
    else passo('info', 'Apague <code>' . h(basename($zip)) . '</code> pelo File Manager.');
}
if (@unlink(__FILE__)) passo('ok', 'Este script se apagou.');
else passo('info', 'Apague <code>finalizar-atualizacao.php</code> pelo File Manager.');

fim('Atualização concluída');
