<?php
// ──────────────────────────────────────────────────────────────
//  MODELO do api/config.local.php — credenciais do site.
//
//  1. Copie este arquivo para api/config.local.php NO SERVIDOR.
//  2. Troque todos os valores "TROQUE..." pelos reais.
//  3. Nunca coloque o config.local.php no git (o .gitignore já o
//     ignora) e não deixe cópias dele com outra extensão no servidor
//     (.bak, .txt, .old): só .php é executado; qualquer outra cópia
//     pode ser baixada como texto por qualquer pessoa.
// ──────────────────────────────────────────────────────────────

// Banco de dados (CyberPanel → Databases)
define('DB_HOST', 'localhost');
define('DB_NAME', 'TROQUE-pelo-nome-do-banco');
define('DB_USER', 'TROQUE-pelo-usuario-do-banco');
define('DB_PASS', 'TROQUE-pela-senha-do-banco');

// Chave que assina os logins do painel: aleatória, 32+ caracteres.
// Para gerar uma, abra o navegador, aperte F12 → Console e cole:
//   btoa(String.fromCharCode(...crypto.getRandomValues(new Uint8Array(48))))
// (ou, num terminal Linux: openssl rand -base64 48)
// Trocar esta chave desloga todo mundo do painel — é o esperado.
define('JWT_SECRET', 'TROQUE-por-uma-chave-aleatoria');

// SMTP — OPCIONAL. Só é usado por formularios/envio_voip.php, que hoje
// nenhuma página do site chama. Sem estas linhas o formulário fica
// desligado (melhor assim: ele envia cópia para o e-mail digitado no
// formulário, o que permite usar o seu servidor para mandar spam).
// define('SMTP_HOST', 'TROQUE-pelo-servidor-smtp');
// define('SMTP_USER', 'TROQUE-pelo-email');
// define('SMTP_PASS', 'TROQUE-pela-senha-do-email');

// Libera api/setup.php e api/migrate-downloads.php (scripts de instalação).
// Deixe comentado; descomente só enquanto for rodar um deles.
// define('ALLOW_SETUP', true);
