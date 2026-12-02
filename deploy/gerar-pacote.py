#!/usr/bin/env python3
"""Gera o pacote de atualização do site (Pagina de Conexoes) para o CyberPanel.

    python3 deploy/gerar-pacote.py --base <commit que está no servidor>

O .zip contém só os arquivos que mudaram entre --base e o HEAD (lidos do git,
não da pasta: alterações não commitadas ficam de fora), na raiz do zip, para
extrair direto na public_html. Junto vai finalizar-atualizacao.php, com o
SHA-256 de cada arquivo, que no servidor:
  - confere se a extração sobrescreveu tudo (e reextrai o que faltar);
  - cria api/config.local.php (credenciais fora do código) se ainda não existir;
  - ativa o api/config.php novo, que vai no zip como api/config.novo.php para
    não derrubar o site entre a extração e a criação do config.local.php;
  - apaga os scripts de instalação, o .zip e a si mesmo.

Nunca vão no pacote: setup.php, migrate-downloads.php (scripts de instalação),
config.local.example.php e .gitignore.
"""
import argparse, datetime, hashlib, os, re, subprocess, sys, zipfile

SITE = 'Pagina de Conexoes'
NOME_ZIP = 'atualizacao-netecia.zip'
FORA = {'api/setup.php', 'api/migrate-downloads.php', 'api/config.local.example.php'}
RENOMEAR = {'api/config.php': 'api/config.novo.php'}
AQUI = os.path.dirname(os.path.abspath(__file__))
TOPO = subprocess.run(['git', '-C', AQUI, 'rev-parse', '--show-toplevel'],
                      capture_output=True, check=True, text=True).stdout.strip()


def git(*args, binario=False):
    r = subprocess.run(['git', '-C', TOPO, *args], capture_output=True, check=True)
    return r.stdout if binario else r.stdout.decode('utf-8')


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('--base', required=True, help='commit que está hoje no servidor')
    ap.add_argument('--alvo', default='HEAD', help='commit a publicar (padrão: HEAD)')
    ap.add_argument('--saida', default=os.path.join(AQUI, 'saida', NOME_ZIP))
    a = ap.parse_args()

    base = git('rev-parse', '--short', a.base + '^{commit}').strip()
    alvo = git('rev-parse', '--short', a.alvo + '^{commit}').strip()
    mudou = git('diff', '--name-status', '--no-renames', '-z', base, alvo, '--', SITE).split('\0')
    pares = list(zip(mudou[0::2], mudou[1::2]))

    removidos = [c for st, c in pares if st == 'D']
    if removidos:
        sys.exit('Arquivos removidos entre base e alvo (o pacote não apaga nada no servidor):\n  '
                 + '\n  '.join(removidos) + '\nApague-os à mão no servidor ou ajuste este script.')

    arquivos = {}   # caminho no zip -> bytes
    for st, caminho in pares:
        rel = caminho[len(SITE) + 1:]
        if rel in FORA or os.path.basename(rel) == '.gitignore':
            continue
        arquivos[RENOMEAR.get(rel, rel)] = git('show', f'{alvo}:{caminho}', binario=True)
    if not arquivos:
        sys.exit('Nada mudou no site entre base e alvo.')

    # Senhas de instalação que já estiveram no setup.php: o finalizador avisa se
    # algum usuário do painel ainda usa uma delas. Ficam só no pacote, nunca no git.
    padrao = set()
    for c in git('log', '--format=%H', alvo, '--', f'{SITE}/api/setup.php').split():
        try:
            fonte = git('show', f'{c}:{SITE}/api/setup.php')
        except subprocess.CalledProcessError:
            continue
        padrao.update(re.findall(r"password_hash\(\s*'([^'\\]+)'", fonte))
    php_str = lambda v: "'" + v.replace('\\', '\\\\').replace("'", "\\'") + "'"

    manifesto = ''.join(f"    {repr(r)} => '{hashlib.sha256(b).hexdigest()}',\n"
                        for r, b in sorted(arquivos.items()))
    modelo = open(os.path.join(AQUI, 'finalizar-atualizacao.php'), encoding='utf-8').read()
    agora = datetime.datetime.now().strftime('%Y-%m-%d %H:%M')
    for de, para in (('/*__MANIFESTO__*/\n', manifesto), ('/*__SENHAS_PADRAO__*/', ', '.join(map(php_str, sorted(padrao)))),
                     ('__COMMIT__', alvo),
                     ('__BASE__', base), ('__GERADO_EM__', agora)):
        if de not in modelo:
            sys.exit(f'Marcador {de.strip()} não encontrado no modelo.')
        modelo = modelo.replace(de, para)
    arquivos['finalizar-atualizacao.php'] = modelo.encode('utf-8')

    # Ordem importa: o extrator do CyberPanel grava entrada por entrada e para no
    # primeiro erro, sem desfazer. O finalizador vai primeiro (para existir mesmo
    # se a extração parar no meio: ele reextrai o resto), depois os arquivos que
    # ainda não existem no servidor, depois os que serão sobrescritos.
    # Sem entradas de pasta: os extratores criam as pastas sozinhos.
    def existe_na_base(r):
        return subprocess.run(['git', '-C', TOPO, 'cat-file', '-e', f'{base}:{SITE}/{r}'],
                              capture_output=True).returncode == 0
    ordem = sorted(arquivos, key=lambda r: (r != 'finalizar-atualizacao.php', existe_na_base(r), r))

    quando = datetime.datetime.fromtimestamp(int(git('log', '-1', '--format=%ct', alvo))).timetuple()[:6]
    os.makedirs(os.path.dirname(os.path.abspath(a.saida)), exist_ok=True)
    with zipfile.ZipFile(a.saida, 'w', zipfile.ZIP_DEFLATED) as z:
        for r in ordem:
            zi = zipfile.ZipInfo(r, quando)
            zi.external_attr = 0o100644 << 16
            zi.compress_type = zipfile.ZIP_DEFLATED
            z.writestr(zi, arquivos[r])

    soma = hashlib.sha256(open(a.saida, 'rb').read()).hexdigest()
    print(f'Pacote: {a.saida}  ({os.path.getsize(a.saida) // 1024} KB, sha256 {soma[:16]}…)')
    print(f'Servidor em {base} -> {alvo}: {len(arquivos) - 1} arquivo(s) + finalizar-atualizacao.php')
    for r in ordem:
        print('  ' + r + ('' if existe_na_base(r) or r == 'finalizar-atualizacao.php' else '   (novo)'))
    print(f'Senhas padrão antigas embutidas no finalizador: {len(padrao)}')
    sujos = git('status', '--porcelain', '--', SITE).strip()
    if sujos:
        print('\nATENÇÃO: há alterações não commitadas no site; elas NÃO estão no pacote.')


if __name__ == '__main__':
    main()
