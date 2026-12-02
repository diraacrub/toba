# Deploy de catedras para Claude Code (huayca)

`deploy/catedras-deploy` es lo único que puede ejecutar la clave
`~/.ssh/claude_huayca_deploy`: `estado` (qué está desplegado y qué falta) y
`deploy` (`git pull --ff-only` de `origin/main` en `/opt/catedras` y
`bin/toba proyecto regenerar -p catedras`). Corre como `huayca`, dueño de
`/opt/catedras`: no usa sudo. No da shell, no toca la base de datos y no
despliega si `origin/main` no avanza en línea recta (los cambios locales del servidor se dejan; si un commit los toca, git se niega).
Cada deploy queda en `~huayca/catedras-deploy.log`.

Es una clave distinta de `claude_huayca` (deptos) y de `claude_huayca_toba`
(lectura): sshd usa solo la primera línea de `authorized_keys` que coincide
con una clave.

## Instalar

En la máquina de Claude (diraa), la clave, sin passphrase:

```bash
ssh-keygen -t ed25519 -N '' -C claude_huayca_deploy -f ~/.ssh/claude_huayca_deploy
```

El script, de root, para que `huayca` no lo pueda editar (pide la contraseña de `huayca`):

```bash
scp ~/toba-desarrollo/toba/deploy/catedras-deploy huayca@huayca.crub.uncoma.edu.ar:/tmp/
ssh -t huayca@huayca.crub.uncoma.edu.ar \
  'sudo install -o root -g root -m 755 /tmp/catedras-deploy /usr/local/bin/catedras-deploy && rm /tmp/catedras-deploy'
```

La clave, atada a ese único comando:

```bash
printf 'command="/usr/local/bin/catedras-deploy",restrict %s claude_huayca_deploy\n' \
  "$(cut -d' ' -f1,2 ~/.ssh/claude_huayca_deploy.pub)" |
  ssh huayca@huayca.crub.uncoma.edu.ar 'cat >> ~/.ssh/authorized_keys'
```

## Usar

```bash
D="ssh -i $HOME/.ssh/claude_huayca_deploy -o IdentitiesOnly=yes huayca@huayca.crub.uncoma.edu.ar"
$D estado
$D deploy
```

## Actualizar el script

Igual que al instalar (el `scp` y el `sudo install`); la línea de
`authorized_keys` no cambia.

## Cortar el acceso

Borrar la línea que termina en `claude_huayca_deploy` de `~/.ssh/authorized_keys`
en huayca.
