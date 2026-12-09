# Serveur MCP FLEXIcontent

Serveur MCP qui expose l’API JSON:API FLEXIcontent de Joomla (transport stdio
par défaut, ou HTTP Streamable). Il ne modifie pas le cœur FLEXIcontent : il
traduit les outils MCP en appels `Bearer` vers `/api/index.php/v1/flexicontent`.

## Installation

```sh
cd repos/flexicontent-cck/mcp
python3 -m venv .venv
.venv/bin/python -m pip install -e .
```

`-e .` installe la commande `flexicontent-mcp` dans le venv. Pour une
installation non éditable : `.venv/bin/python -m pip install .`.

## Configuration

Priorité : **options CLI > variables d’environnement > profil TOML > défauts**.

Profil dans `$XDG_CONFIG_HOME/flexicontent-mcp/config.toml`
(`~/.config/flexicontent-mcp/config.toml` par défaut) :

```toml
default_profile = "dev"

[profiles.dev]
label = "Développement DDEV"
base_url = "https://flexi-dev.ddev.site/api/index.php/v1/flexicontent"
token_env = "FLEXI_API_TOKEN"
verify_ssl = false

[profiles.prod]
label = "Production"
base_url = "https://example.com/api/index.php/v1/flexicontent"
token_file = "prod.token"     # relatif au fichier de configuration, 0600
read_only = true
```

Chaque profil est un **site**. Un même serveur MCP peut en déclarer plusieurs :
`flexi_list_sites` les affiche, `flexi_use_site` change le site actif pour la
suite de la conversation, et chaque réponse contient le champ `site`. Les tokens
sont lus à la première utilisation du site, donc un site mal configuré ne bloque
pas les autres.

```sh
flexicontent-mcp --list-sites           # liste les sites configurés
flexicontent-mcp --site prod            # alias de --profile
```

Le token peut venir de `token_env`, `token_file` ou `token_command` (commande
qui l’affiche sur stdout, analysée comme argv, sans shell). Le fichier de
configuration peut être changé avec `--config` ou `FLEXI_CONFIG`.

```sh
flexicontent-mcp --profile dev
flexicontent-mcp --base-url https://... --token-env MY_TOKEN --no-verify-ssl
flexicontent-mcp --profile prod --read-only
flexicontent-mcp --help
```

### Variables d’environnement

| Variable | Requise | Défaut | Rôle |
|---|---|---|---|
| `FLEXI_BASE_URL` | oui | — | URL de base de l’API, sans slash final |
| `FLEXI_API_TOKEN` | oui* | — | Token Joomla API (Bearer) |
| `FLEXI_PROFILE` | non | — | Profil (site) à utiliser |
| `FLEXI_CONFIG` | non | — | Chemin du fichier TOML |
| `FLEXI_JOURNAL_DIR` | non | `~/.local/state/flexicontent-mcp/journal` | Journal des écritures |
| `FLEXI_TOKEN_ENV` / `FLEXI_TOKEN_FILE` / `FLEXI_TOKEN_COMMAND` | non | — | Source du token |
| `FLEXI_READONLY` | non | `0` | `1` désactive `create`/`update`/`delete` |
| `FLEXI_VERIFY_SSL` | non | `1` | `0` accepte le certificat DDEV auto-signé |
| `FLEXI_TIMEOUT` | non | `30` | Timeout HTTP en secondes |
| `FLEXI_MAX_LIMIT` | non | `100` | Plafond de `limit` pour toutes les listes |
| `FLEXI_TRANSPORT` | non | `stdio` | `stdio`, `sse` ou `streamable-http` |
| `FLEXI_HOST` / `FLEXI_PORT` | non | `127.0.0.1` / `8000` | Écoute HTTP |
| `FLEXI_ALLOWED_HOSTS` / `FLEXI_ALLOWED_ORIGINS` | non | — | Listes séparées par des virgules (HTTP) |

\* Ou une autre source de token (`token_env`, `token_file`, `token_command`).

## Transports

stdio par défaut. Pour un client distant ou web :

```sh
flexicontent-mcp --profile prod --transport streamable-http --port 8000 \
  --allowed-host mcp.example.com:*
```

Endpoint : `http://127.0.0.1:8000/mcp`. Écouter sur `127.0.0.1` et placer un
reverse proxy authentifié devant avant exposition. Le token Joomla reste côté
serveur. Voir [`docs/mcp-clients.md`](../docs/mcp-clients.md) pour OpenCode,
Claude Desktop, Claude Code, Cursor, VS Code/Copilot et Windsurf. Tutoriels prêts
à publier : [`docs/tutoriel-mcp.md`](../docs/tutoriel-mcp.md) (français) et
[`docs/tutorial-mcp.md`](../docs/tutorial-mcp.md) (English).

## Configuration OpenCode

```jsonc
{
  "$schema": "https://opencode.ai/config.json",
  "mcp": {
    "servers": {
      "flexicontent": {
        "type": "local",
        "command": ["flexicontent-mcp", "--profile", "prod"],
        "environment": {
          "FLEXI_API_TOKEN": "{env:FLEXI_API_TOKEN}"
        }
      }
    }
  }
}
```

Sur le poste de dev DDEV, `run-dev.sh` lit automatiquement `admin_token` depuis
`bruno/flexicontent-api/environments/dev.bru` et utilise `config.dev.toml` :
aucun secret dans `opencode.json`. Configuration réellement utilisée :

```jsonc
{
  "$schema": "https://opencode.ai/config.json",
  "mcp": {
    "servers": {
      "flexicontent": {
        "type": "local",
        "command": ["/home/yannick/www/flexi-dev/repos/flexicontent-cck/mcp/run-dev.sh"]
      }
    }
  }
}
```

Vérification :

```sh
opencode mcp list
```

## Outils

| Outil | Accès | Rôle |
|---|---|---|
| `flexi_list_sites` | lecture | Sites configurés et site actif |
| `flexi_use_site` | lecture | Change le site actif (`site`) |
| `flexi_list_actions` | lecture | Dernières écritures journalisées |
| `flexi_preview_undo` | lecture | Aperçu d’annulation, sans écriture |
| `flexi_undo` | écriture | Annule une opération sur son site d’origine |
| `flexi_restore_item` | écriture | Sort un item de la corbeille ; `site`, `dry_run` |
| `flexi_search_items` | lecture | Recherche d’items avec filtres JSON:API |
| `flexi_get_item` | lecture | Détail d’un item + `flexi_fields` |
| `flexi_list_taxonomies` | lecture | Catégories, tags, types, champs |
| `flexi_get_taxonomy` | lecture | Détail d’un type, champ, catégorie ou tag |
| `flexi_describe` | lecture | Ids/noms et schémas `kind="taxonomies"` |
| `flexi_create_item` | écriture | `POST /items` ; `site`, `dry_run` |
| `flexi_update_item` | écriture | `PATCH /items/{id}` partiel, y compris `catid` ; `site`, `dry_run` |
| `flexi_delete_item` | écriture | Corbeille (`state=-2`), ou `DELETE /items/{id}` si `hard=true` ; `site`, `dry_run`, `confirm` |
| `flexi_upload_file` | écriture | Upload image/fichier (`POST /media`) ; `site`, `dry_run` |
| `flexi_create_taxonomy` | écriture | `POST /{types,fields,categories,tags}` ; `site`, `dry_run` |
| `flexi_update_taxonomy` | écriture | `PATCH /{resource}/{id}` partiel ; `site`, `dry_run` |
| `flexi_delete_taxonomy` | écriture | `DELETE /{resource}/{id}` ; `site`, `dry_run`, `confirm` |

Les écritures suivent l’ACL du token Joomla. `FLEXI_READONLY=1` permet de
brancher le même serveur sur un profil OpenCode en lecture seule.

Chaque écriture renvoie un `operation_id` et enregistre l’état complet
avant/après dans un journal JSONL par site
(`$XDG_STATE_HOME/flexicontent-mcp/journal`, ou `FLEXI_JOURNAL_DIR` /
`--journal-dir`). `flexi_list_actions` liste les dernières opérations (avec leur
site) et `flexi_preview_undo` montre ce qu’une annulation changerait, sans rien
écrire. Rétention par défaut : 1000 entrées et 30 jours par site.

`flexi_undo` applique l’action compensatoire sur le **site d’origine** de
l’opération, même si un autre site est actif :

| Opération | Annulation |
|---|---|
| `create` item | corbeille (`state=-2`) |
| `update` item | `PATCH` des attributs et champs personnalisés d’avant |
| soft delete item | restauration à l’état d’avant |
| `create` taxonomie | suppression de l’enregistrement créé |
| `update` taxonomie | `PATCH` des attributs d’avant |
| hard delete, `delete` taxonomie, upload | non annulable (l’API ne permet pas de restaurer) |

Par défaut l’annulation refuse d’écraser une modification plus récente
(conflit détecté sur les attributs journalisés) ; `force=true` passe outre.
`flexi_delete_item` fait une corbeille par défaut, donc il est annulable ;
`hard=true` est définitif. `flexi_restore_item` sort un item de la corbeille et
reprend l’état qu’il avait avant la suppression (ou `state=` explicite).

### Garde-fous multi-sites

Dès que **plusieurs sites** sont configurés, chaque outil d’écriture exige un
`site` explicite : le site actif ne suffit pas. Avec un seul site, le paramètre
reste optionnel.

Les écritures acceptent `dry_run=true` : le serveur lit l’état courant et
renvoie le payload ou le diff sans rien modifier ni journaliser.

```jsonc
// 1. Vérifier la cible et le diff, sans écrire.
flexi_update_item(151, catid=27, site="client-a", dry_run=True)
// 2. Appliquer.
flexi_update_item(151, catid=27, site="client-a")

// Corbeille : dry_run ne demande pas confirm.
flexi_delete_item(151, site="client-a", dry_run=True)
flexi_delete_item(151, site="client-a", confirm=true)

// Suppression définitive : permanente, avertissement explicite.
flexi_delete_item(151, site="client-a", confirm=true, hard=true)
```

Les suppressions physiques (`hard=true`, `flexi_delete_taxonomy`) renvoient un
`warning` et sont journalisées comme non annulables.

### Récupérer après une erreur de site

1. `flexi_list_actions(all_sites=true, limit=20)` retrouve l’opération : notez
   `operation_id` et `site`.
2. `flexi_preview_undo(operation_id="op_…")` affiche `plan`, `changes` et
   `undoable`.
3. `flexi_undo(operation_id="op_…", confirm=true)` applique l’action
   compensatoire sur le site d’origine, même si un autre site est actif.

Pour une simple corbeille, `flexi_restore_item(id, site="…")` suffit. Si la cible
a changé depuis l’écriture, l’undo est refusé pour conflit ; relisez l’état puis
utilisez `force=true` seulement si c’est volontaire.

Exemples :

```jsonc
// flexi_describe(kind="taxonomies") donne les attributs autorisés par ressource.
flexi_create_taxonomy("types", {"name": "Reglementation", "alias": "reglementation"})
flexi_create_taxonomy("fields", {"label": "Numéro", "name": "numero", "field_type": "text"})
flexi_create_taxonomy("categories", {"title": "Actualités", "parent_id": 1})
flexi_create_taxonomy("tags", {"name": "Urgent"})

flexi_update_taxonomy("tags", 42, {"published": 0})
flexi_delete_taxonomy("tags", 42, true)

// Upload : content_path ou content_base64, avec field_id ou field_name.
flexi_upload_file(content_path="/tmp/arbre.png", field_name="image_principale")
flexi_upload_file(filename="arret.pdf", content_base64="...", field_name="fichier_pdf")

// La valeur renvoyée s'attache directement à un item :
flexi_create_item("Arrêté", 24, 11, fields={"image_principale": [{"originalname": "arbre.png"}]})

// Déplacer un item dans une autre catégorie principale :
flexi_update_item(151, catid=27)
```

Exemple de champ `select` filtrable assigné à un type, puis ajouté aux filtres
d'une catégorie :

```jsonc
flexi_create_taxonomy("fields", {
  "label": "type de lois",
  "name": "type_de_lois",
  "field_type": "select",
  "published": 1,
  "isfilter": 1,
  "isadvfilter": 1,
  "tid": [11],
  "attribs": {
    "field_elements": "environnement::environnement%%\r\néconomie::économie%%\r\nsport::sport%%",
    "text_or_value": "1",
    "display_label_filter": "2"
  }
})

flexi_update_taxonomy("categories", 34, {
  "params": { "use_filters": 1, "filters": "136,142" }
})
```

Les ids de type, champ, catégorie et tag renvoyés par ces outils sont les ids
FLEXIcontent à réutiliser dans les écritures d’items.

Fixture `Réglementations` de la base de dev : type **11**, catégorie **34**,
champs **135** (`image_principale`), **136** (`date_publication_reglementation`),
**137** (`lien_site_officiel`) et **142** (`type_de_lois`), items **151-155**.
Répartition de `type_de_lois` : **151/154** = `environnement`, **152/155** =
`économie`, **153** = `sport`. Le champ 142 est filtrable et référencé dans
`params.filters` de la catégorie 34 avec le champ 136.

Les types créés via l’API reçoivent les valeurs par défaut de leur formulaire
XML, comme dans l’administration (notamment `attribs.ilayout = "grid"`). Pour
choisir un autre template : `flexi_create_taxonomy("types", {"name": "...",
"attribs": {"ilayout": "article"}})`.

Note : la suppression d’un tag FLEXIcontent laisse le tag Joomla associé par
défaut (option legacy `remove_cascade_jtags` désactivée). Le champ `jtag_id`
renvoyé en lecture permet de le repérer et de le supprimer via l’API Joomla
`/v1/tags` si nécessaire.

## Uploads

L’endpoint `POST /v1/flexicontent/media` respecte le mode de stockage du champ
image cible :

- **Mode BDD** (`image_source=0`) : le fichier va dans `file_path` (sécurisé) ou
  `media_path` (public) selon `target_dir`, et une entrée `#__flexicontent_files`
  est créée. Le paramètre `secure` de l’outil permet de forcer le choix.
- **Mode dossier** (`image_source>=1`) : `item_id` est obligatoire. L’original
  est écrit dans `<dir>/item_<item_id>_field_<field_id>/original/`, exactement
  là où `image.php` le cherche. Aucune entrée `#__flexicontent_files` n’est
  créée et `secure` vaut `0`. Les miniatures sont générées par FLEXIcontent au
  premier affichage, dans le dossier parent. Le répertoire `original` est
  protégé par un `.htaccess` quand `protect_original=1`.
- Les modes Joomla media manager / intro-full (`image_source<0`) sont refusés.

Les extensions et la taille sont validées avec la configuration du composant
et, si `field_id`/`field_name` est fourni, avec celle du champ cible. Les images
sont vérifiées avec `getimagesizefromstring()` puis décodées avec
`imagecreatefromstring()` : un PNG tronqué ou corrompu est rejeté au lieu de
produire une valeur inutilisable.

Le champ `field_value` de la réponse est directement utilisable dans `fields` :
une liste d’objets `originalname` pour un champ `image`, l’id du fichier pour
un champ `file`/`media`. La réponse indique aussi `storage`
(`flexicontent_files` ou `field_folder`).

```python
flexi_upload_file(content_path="/tmp/photo.png", field_name="image_principale", item_id=151)
```

Le serveur accepte soit du contenu base64, soit un chemin local lisible par le
processus MCP. Dans les deux cas, un seul doit être fourni. Les écritures sont
également bloquées par `FLEXI_READONLY=1`.

## Tests

```sh
.venv/bin/python -m unittest discover -s tests -v
```
