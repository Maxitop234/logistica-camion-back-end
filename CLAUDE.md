# CLAUDE.md

Claude Code: las instrucciones del proyecto viven en AGENTS.md (compartidas con otros agentes).

@AGENTS.md

## ⚠️ Regla: sin atribución a la IA

- Claude Code puede hacer commits y push a `main` **cuando Nelson lo pida**.
- **Nunca** debe haber atribución a la IA en nada: ni `Co-Authored-By`, ni "Generated with", ni menciones a Claude, Anthropic o la IA en commits, mensajes, ramas, etiquetas, releases, notas de versión, README, código, comentarios ni documentos.
- Antes de **cada** commit y **cada** push se verifica que se cumpla y que el autor sea el usuario de git de Nelson. Si algo no cumple, detenerse y avisar.
- Los hooks de `scripts/git-hooks/` lo hacen cumplir (instalar con `scripts/instalar-hooks.sh`).
