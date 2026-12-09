# Brancher le serveur MCP FLEXIcontent sur différents clients

Le serveur parle le **Model Context Protocol** standard. Tous les clients qui
supportent MCP peuvent donc l'utiliser : rien n'est propre à OpenCode.

Deux transports sont disponibles :

| Transport | Quand l'utiliser | Option serveur |
|---|---|---|
| **stdio** (défaut) | Client local qui lance le processus lui-même | défaut, `--transport stdio` |
| **Streamable HTTP** | Client distant, web, ou processus partagé | `--transport streamable-http`, endpoint `/mcp` |

## Prérequis commun

Le serveur n'a besoin que de deux réglages : l'URL de l'API et un token Joomla.
Trois façons de les fournir, par ordre de priorité :

1. options CLI (`--base-url`, `--token-env`, `--token-file`, `--token-command`) ;
2. variables d'environnement (`FLEXI_BASE_URL`, `FLEXI_API_TOKEN`, …) ;
3. profil dans `~/.config/flexicontent-mcp/config.toml`.

Exemple de profil :

```toml
default_profile = "dev"

[profiles.dev]
base_url = "https://flexi-dev.ddev.site/api/index.php/v1/flexicontent"
token_env = "FLEXI_API_TOKEN"
verify_ssl = false

[profiles.prod]
base_url = "https://example.com/api/index.php/v1/flexicontent"
token_file = "prod.token"      # relatif au fichier de configuration, 0600
read_only = true
```

Le lancement devient alors simplement `flexicontent-mcp --profile dev`.
Voir [`mcp/README.md`](../mcp/README.md) pour la liste complète des options.

> **Ne jamais coller de token dans un fichier de configuration de client.**
> Utiliser une référence d'environnement (`{env:NAME}` pour OpenCode,
> `${env:NAME}` pour Cursor, `${NAME}` pour VS Code), un fichier de token en
> `0600`, ou `--token-command`. La commande doit afficher uniquement le token
> sur stdout (ex. trousseau macOS ci-dessous) ; elle est exécutée comme argv,
> sans shell.

## Un seul serveur pour plusieurs sites

Chaque `[profiles.*]` est un **site** : un Joomla (et une structure FLEXIcontent)
distinct. Une seule entrée MCP suffit, même avec plusieurs sites.

```toml
default_profile = "dev"

[profiles.dev]
label = "Développement"
base_url = "https://flexi-dev.ddev.site/api/index.php/v1/flexicontent"
token_env = "FLEXI_API_TOKEN"
verify_ssl = false

[profiles.client-a]
label = "Client A"
base_url = "https://a.example.com/api/index.php/v1/flexicontent"
token_file = "client-a.token"

[profiles.prod]
label = "Production"
base_url = "https://example.com/api/index.php/v1/flexicontent"
token_file = "prod.token"
read_only = true
```

- `flexicontent-mcp --list-sites` liste les sites ; `--site <nom>` (alias de
  `--profile`) choisit le site actif au démarrage.
- En conversation, `flexi_list_sites` affiche les sites et le site actif,
  `flexi_use_site` bascule, et chaque réponse contient le champ `site`.
- Les tokens sont lus à la première utilisation : un site mal configuré ne bloque
  pas les autres.
- Les structures peuvent différer : appeler `flexi_describe` après chaque
  bascule.

### Écritures : `site` explicite obligatoire

Dès que **deux sites ou plus** sont configurés, le site actif ne suffit plus pour
une écriture : les huit outils d'écriture exigent `site="..."`. Avec un seul
site, le paramètre reste optionnel.

```jsonc
// Refusé : ambigu avec plusieurs sites.
flexi_update_item(151, catid=27)

// Correct : prévisualiser, puis appliquer.
flexi_update_item(151, catid=27, site="client-a", dry_run=True)
flexi_update_item(151, catid=27, site="client-a")
```

Un site `read_only = true` refuse toute écriture, même avec le bon `site`.

## Journal, annulation et récupération

Chaque écriture renvoie un `operation_id` et enregistre l'état **avant/après**
dans un journal JSONL par site :

```
~/.local/state/flexicontent-mcp/journal/<site>.jsonl
```

Le chemin se change avec `FLEXI_JOURNAL_DIR` ou `--journal-dir`. Rétention par
défaut : 1000 entrées et 30 jours par site.

| Outil | Rôle |
|---|---|
| `flexi_list_actions` | Liste les écritures récentes (site actif, `site=`, ou `all_sites=true`) |
| `flexi_preview_undo` | Montre le plan d'annulation et le diff, sans écrire |
| `flexi_undo` | Applique l'action compensatoire sur le **site d'origine** |
| `flexi_restore_item` | Sort un item de la corbeille (état d'avant, ou `state=`) |

`flexi_undo` cible toujours le site enregistré dans l'opération, même si un autre
site est actif depuis. Il exige `confirm=true` et refuse d'écraser une
modification plus récente (conflit sur les attributs journalisés), sauf avec
`force=true`.

### Récupérer après une erreur de site

1. `flexi_list_actions(all_sites=true, limit=20)` pour retrouver l'opération :
   notez son `operation_id` et son site.
2. `flexi_preview_undo(operation_id="op_…")` : vérifiez `undoable`, `plan` et
   `changes`.
3. `flexi_undo(operation_id="op_…", confirm=true)` : l'écriture compensatoire
   part sur le site d'origine, pas sur le site actif.

Si l'item a seulement été mis à la corbeille, `flexi_restore_item(id,
site="…")` suffit. Une suppression `hard=true`, une suppression de taxonomie ou
un upload ne sont pas annulables ; `flexi_preview_undo` le signale avec
`undoable: false`.

## OpenCode (V2)

Local, avec référence d'environnement :

```jsonc title="opencode.json"
{
  "$schema": "https://opencode.ai/config.json",
  "mcp": {
    "servers": {
      "flexicontent": {
        "type": "local",
        "command": ["flexicontent-mcp", "--profile", "dev"],
        "environment": {
          "FLEXI_API_TOKEN": "{env:FLEXI_API_TOKEN}"
        }
      }
    }
  }
}
```

Vérification : `opencode mcp list` doit afficher `✓ flexicontent  connected`.

Distant (serveur HTTP) :

```jsonc
{
  "mcp": {
    "servers": {
      "flexicontent": {
        "type": "remote",
        "url": "https://mcp.example.com/mcp",
        "oauth": false
      }
    }
  }
}
```

`oauth: false` est indispensable : le serveur s'authentifie auprès de Joomla
côté serveur, pas auprès du client.

## Claude Desktop

Fichier `~/Library/Application Support/Claude/claude_desktop_config.json`
(macOS), `%APPDATA%\Claude\claude_desktop_config.json` (Windows) ou
`~/.config/Claude/claude_desktop_config.json` (Linux) :

```json
{
  "mcpServers": {
    "flexicontent": {
      "command": "/chemin/du/venv/bin/flexicontent-mcp",
      "args": [
        "--profile", "dev",
        "--token-command", "security find-generic-password -s flexicontent-dev -w"
      ]
    }
  }
}
```

Le trousseau macOS stocke le token une fois :

```sh
security add-generic-password -s flexicontent-dev -a "$USER" -w
```

Sans trousseau, remplacer par `"--token-file", "/chemin/secret.token"` (fichier
en `0600`) ou par `"--token-env", "FLEXI_API_TOKEN"` avec `env` fourni par le
client. Redémarrer Claude Desktop après modification. Les journaux MCP se trouvent dans
`~/Library/Logs/Claude` (macOS), `%APPDATA%\Claude\logs` (Windows) ou
`~/.config/Claude/logs` (Linux).

## Claude Code

En ligne de commande :

```sh
claude mcp add --transport stdio flexicontent -- \
  /chemin/du/venv/bin/flexicontent-mcp --profile dev \
  --token-command "security find-generic-password -s flexicontent-dev -w"
```

Ou dans `.mcp.json` à la racine du projet (format partageable) :

```json
{
  "mcpServers": {
    "flexicontent": {
      "type": "stdio",
      "command": "/chemin/du/venv/bin/flexicontent-mcp",
      "args": [
        "--profile", "dev",
        "--token-command", "security find-generic-password -s flexicontent-dev -w"
      ]
    }
  }
}
```

`${FLEXI_API_TOKEN}` dans `env` fonctionne aussi, mais `--token-command` évite
de faire dépendre la configuration du trousseau du client.

Vérification : `claude mcp list` puis `/mcp` dans la session.

## Cursor

Fichier `~/.cursor/mcp.json` (global) ou `<workspace>/.cursor/mcp.json` :

```json
{
  "mcpServers": {
    "flexicontent": {
      "type": "stdio",
      "command": "/chemin/du/venv/bin/flexicontent-mcp",
      "args": [
        "--profile", "dev",
        "--token-command", "security find-generic-password -s flexicontent-dev -w"
      ]
    }
  }
}
```

Cursor résout `${env:FLEXI_API_TOKEN}` dans `env` pour un serveur stdio ; le CLI
Cursor utilise plutôt `${FLEXI_API_TOKEN}`. `--token-command` reste le plus
portable entre les deux.

Format portable dans `.mcp.json` à la racine du workspace :

```json
{
  "mcpServers": {
    "flexicontent": {
      "type": "stdio",
      "command": "/chemin/du/venv/bin/flexicontent-mcp",
      "args": [
        "--profile", "dev",
        "--token-command", "security find-generic-password -s flexicontent-dev -w"
      ],
      "tools": ["*"]
    }
  }
}
```

VS Code accepte aussi `"env": { "FLEXI_API_TOKEN": "${FLEXI_API_TOKEN}" }`.
Pour un serveur HTTP, remplacer l'entrée par :

```json
{
  "mcpServers": {
    "flexicontent": {
      "type": "http",
      "url": "http://127.0.0.1:8000/mcp",
      "tools": ["*"]
    }
  }
}
```

Les anciens fichiers `.vscode/mcp.json` utilisent un format différent
(`servers` au lieu de `mcpServers`) ; préférer `.mcp.json` pour les nouvelles
configurations.

## Windsurf

Fichier `~/.codeium/windsurf/mcp_config.json` :

```json
{
  "mcpServers": {
    "flexicontent": {
      "command": "/chemin/du/venv/bin/flexicontent-mcp",
      "args": [
        "--profile", "dev",
        "--token-file", "/chemin/secret.token"
      ]
    }
  }
}
```

## Mode HTTP partagé

Démarrage :

```sh
flexicontent-mcp --profile prod \
  --transport streamable-http \
  --host 127.0.0.1 --port 8000 \
  --allowed-host mcp.example.com:*
```

Points importants :

- le token Joomla reste dans le profil du serveur, jamais chez le client ;
- écouter sur `127.0.0.1` et passer par un reverse proxy authentifié
  (HTTPS + Basic/Bearer/OAuth) avant toute exposition ;
- `--allowed-host` / `--allowed-origin` sont nécessaires derrière un proxy,
  sinon la protection anti-DNS-rebinding du SDK rejette les requêtes ;
- les clients HTTP se connectent à `https://mcp.example.com/mcp`.

Le mode HTTP partage un seul **site actif** pour tous les clients du processus
(`flexi_use_site` est global). En multi-sites, passez donc `site="…"` sur chaque
écriture et vérifiez `flexi_list_sites` : ne comptez pas sur une bascule faite par
un autre client.

## Vérification rapide (stdio)

```sh
printf '%s\n' \
  '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"smoke","version":"1"}}}' \
  | FLEXI_BASE_URL=https://flexi-dev.ddev.site/api/index.php/v1/flexicontent \
    FLEXI_API_TOKEN=... \
    /chemin/du/venv/bin/flexicontent-mcp
```

La réponse doit contenir `serverInfo` avec le nom `flexicontent` et une liste
de 18 outils via `tools/list`.
