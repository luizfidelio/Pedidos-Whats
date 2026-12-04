#!/usr/bin/env python3
"""Gera o diagnostico-site.php pronto para enviar à public_html.

Embute o api/config.php atual (sem senhas) para a página poder instalá-lo
quando o do servidor estiver ausente, antigo ou com erro.

Uso:  python3 deploy/gerar-diagnostico.py <arquivo-de-saída>
"""
import base64, hashlib, pathlib, subprocess, sys
from datetime import datetime

raiz = pathlib.Path(__file__).resolve().parent.parent
modelo = (raiz / 'deploy' / 'diagnostico-site.php').read_text(encoding='utf-8')
config = (raiz / 'Pagina de Conexoes' / 'api' / 'config.php').read_bytes()
commit = subprocess.run(['git', '-C', str(raiz), 'rev-parse', '--short', 'HEAD'],
                        capture_output=True, text=True).stdout.strip() or '?'

saida = (modelo
         .replace('__CONFIG_PHP_B64__', base64.b64encode(config).decode())
         .replace('__CONFIG_PHP_SHA256__', hashlib.sha256(config).hexdigest())
         .replace('__GERADO_EM__', datetime.now().strftime('%Y-%m-%d %H:%M'))
         .replace('__COMMIT__', commit))
for marca in ('__CONFIG_PHP_B64__', '__CONFIG_PHP_SHA256__', '__GERADO_EM__', '__COMMIT__'):
    assert marca not in saida, marca
destino = pathlib.Path(sys.argv[1])
destino.write_text(saida, encoding='utf-8')
print(f'{destino} gerado (config.php embutido: sha256 {hashlib.sha256(config).hexdigest()[:12]}…)')
