# CLAUDE.md

Claude Code: las instrucciones del proyecto viven en AGENTS.md (compartidas con otros agentes).

@AGENTS.md

## ⚠️ Regla: sin atribución a la IA

- Claude Code puede hacer commits y push a `main` sin esperar que Nelson lo pida cada vez, con una condición obligatoria: **ningún commit puede tener atribución a una IA**. Antes de cada push se verifica que el mensaje no tenga `Co-Authored-By`, `Generated with…`, `Claude-Session`, menciones a Claude, Anthropic ni a ninguna IA, ni emojis de robot; que autor y committer sean el usuario de git de Nelson (`git config user.name` y `user.email`); y se comprueba con `git log -1 --format=full` tras cada commit. Si algo tiene atribución, se corrige con `git commit --amend` antes del push. Los archivos se agregan por nombre (nunca `git add -A` ni `git add .`) y nunca se versionan claves, tokens ni contraseñas.
- **Nunca** debe haber atribución a la IA en nada: ni `Co-Authored-By`, ni "Generated with", ni menciones a Claude, Anthropic o la IA en commits, mensajes, ramas, etiquetas, releases, notas de versión, README, código, comentarios ni documentos.
- Antes de **cada** commit y **cada** push se verifica que se cumpla y que el autor sea el usuario de git de Nelson. Si algo no cumple, detenerse y avisar.
- Los hooks de `scripts/git-hooks/` lo hacen cumplir (instalar con `scripts/instalar-hooks.sh`).
