"""MCP tools for the FLEXIcontent Joomla JSON:API."""

from __future__ import annotations

import base64
import logging
from functools import lru_cache
from pathlib import Path
from typing import Annotated, Any, Literal

from mcp.server.fastmcp import FastMCP
from mcp.types import ToolAnnotations
from pydantic import Field

from .api import (
    FlexiApiError,
    FlexiClient,
    Params,
    compact_item,
    compact_taxonomy,
)
from . import journal
from .cli import build_parser, config_overrides
from .config import Config, SiteInfo

LOGGER = logging.getLogger("flexicontent_mcp")

SERVER_INSTRUCTIONS = """
FLEXIcontent content management tools backed by the Joomla JSON:API.

Before creating or editing an item, call flexi_describe to discover the valid
type ids, category ids and custom field names. Use those exact FLEXIcontent ids
in write payloads: tag_ids/category_ids are FLEXIcontent ids, while the read API
also exposes Joomla tag ids in relationships. Prefer small searches, then
flexi_get_item for the full record including flexi_fields.

Types, fields, categories and tags can also be created, updated and deleted
with flexi_create_taxonomy / flexi_update_taxonomy / flexi_delete_taxonomy.
Call flexi_describe(kind="taxonomies") first for the allowed attributes of each
resource and its defaults. Writes respect the Joomla API token's ACL.
Deletion requires confirm=true.

Images and files are uploaded with flexi_upload_file. Pass its field_value in
the 'fields' object of flexi_create_item/flexi_update_item to attach the upload
to an item. An optional field_id (or field_name) applies that field's extension
and size limits and chooses the right storage area.

Multiple Joomla sites can be configured. Call flexi_list_sites to see them and
flexi_use_site to switch the active site; every tool response includes the site
it came from. Sites may have different types, categories and fields, so call
flexi_describe again after switching before building a write payload.

Write tools return an operation_id and record before/after snapshots in a local
journal. Use flexi_list_actions to review recent writes and flexi_preview_undo
to inspect what an undo would change before applying it. flexi_undo compensates
a write on the site where it happened; flexi_delete_item moves an item to the
trash by default (hard=true deletes it permanently and cannot be undone) and
flexi_restore_item takes it back out of the trash.

When several sites are configured, every write requires an explicit site
argument: the active site is not enough for a write. Start with dry_run=true to
see the payload or diff without touching the site, then repeat the call without
dry_run. Destructive calls also require confirm=true.
""".strip()

TaxonomyResource = Literal["categories", "tags", "types", "fields"]

TAXONOMY_SCHEMAS: dict[str, dict[str, Any]] = {
    "types": {
        "required": ["name"],
        "defaults": {"published": 1, "itemscreatable": 0, "access": 1},
        "allowed": [
            "name", "alias", "description", "published", "itemscreatable",
            "access", "attribs", "layouts", "iflayout",
        ],
    },
    "fields": {
        "required": ["label"],
        "defaults": {
            "field_type": "text", "published": 1, "access": 1,
            "ordering": 999, "tid": [],
        },
        "allowed": [
            "field_type", "name", "label", "description", "published", "access",
            "ordering", "issearch", "isadvsearch", "isfilter", "isadvfilter",
            "untranslatable", "formhidden", "valueseditable", "edithelp",
            "positions", "attribs", "tid", "type_ids", "types", "layouts",
            "iflayout",
        ],
    },
    "categories": {
        "required": ["title"],
        "defaults": {"parent_id": 1, "published": 1, "access": 1, "language": "*"},
        "allowed": [
            "title", "alias", "parent_id", "published", "access", "language",
            "note", "description", "metadesc", "metakey", "metadata",
            "params", "layouts",
        ],
    },
    "tags": {
        "required": ["name"],
        "defaults": {"published": 1},
        "allowed": ["name", "alias", "published", "jtag_id"],
    },
}

server = FastMCP("flexicontent", instructions=SERVER_INSTRUCTIONS)


_active_config: Config | None = None
_current_site: str | None = None
_config_cache: dict[str, Config] = {}


def _sites() -> list[SiteInfo]:
    """Describe the configured sites (tokens are never resolved here)."""
    return Config.list_sites()


def current_site() -> str:
    """Return the active site name, defaulting to the configured default site."""
    global _current_site
    if _current_site is None:
        sites = _sites()
        default = next((site for site in sites if site.is_default), None)
        if default is not None:
            _current_site = default.name
        elif sites:
            _current_site = sites[0].name
        else:
            _current_site = "default"
    return _current_site


def set_config(config: Config) -> None:
    """Replace the active configuration (used by the CLI and tests)."""
    global _active_config, _current_site
    _active_config = config
    _current_site = config.profile
    _config_cache.clear()
    _client_for.cache_clear()


def get_config(site: str | None = None) -> Config:
    """Return the configuration of a site, loading it on first use."""
    global _active_config
    name = site or current_site()

    if _active_config is not None and _active_config.profile == name:
        return _active_config

    cached = _config_cache.get(name)
    if cached is None:
        cached = Config.load(profile=name)
        _config_cache[name] = cached
    return cached


@lru_cache(maxsize=None)
def _client_for(config: Config) -> FlexiClient:
    return FlexiClient(config)


def get_client(site: str | None = None) -> FlexiClient:
    """Return the API client for a site (default: the active site)."""
    return _client_for(get_config(site))


def _site_name() -> str:
    """Name of the site a response comes from."""
    return current_site()


def _journal(
    config: Config,
    *,
    resource: str,
    action: str,
    id: int | None = None,
    before: Any = None,
    after: Any = None,
    undo_of: str | None = None,
    extra: dict[str, Any] | None = None,
) -> str | None:
    """Record one write in the journal. Never fails the actual operation."""
    try:
        entry = journal.record(
            site=config.profile,
            resource=resource,
            action=action,
            id=id,
            before=before,
            after=after,
            undo_of=undo_of,
            extra=extra,
            directory=config.journal_dir or None,
        )
    except OSError as exc:
        LOGGER.warning("Could not journal the %s operation: %s", action, exc)
        return None
    return entry.operation_id


def _add(params: Params, key: str, value: Any) -> None:
    if value is not None:
        params.append((key, value))


def _page(limit: int, offset: int) -> tuple[int, int]:
    max_limit = get_config().max_limit
    if limit < 1:
        raise ValueError("limit must be at least 1")
    if offset < 0:
        raise ValueError("offset must be zero or greater")
    return min(limit, max_limit), offset


def _require_writes(config: Config | None = None) -> Config:
    """Return the write target, refusing read-only sites."""
    config = config or get_config()
    if config.read_only:
        raise ValueError(
            f"Site {config.profile!r} is read-only: write tools are disabled"
        )
    return config


def _write_config(site: str | None = None) -> Config:
    """Resolve the site of a write.

    As soon as several sites are configured, the active site is not a safe
    default for a write: the caller must name the target site explicitly.
    """
    if site is None:
        sites = _sites()
        if len(sites) > 1:
            names = ", ".join(f"'{item.name}'" for item in sites)
            raise ValueError(
                "Multiple sites are configured: pass an explicit site to every "
                f"write (one of {names}); the active site is not enough. "
                "Use flexi_list_sites to review them."
            )
    return _require_writes(get_config(site))


def _payload_changes(before: dict[str, Any], payload: dict[str, Any]) -> dict[str, Any]:
    """Describe what a write payload would change, for dry_run responses."""
    changes: dict[str, Any] = {}
    aliases = {"tags": "tag_ids", "categories": "category_ids"}

    for key, value in payload.items():
        if key in ("fields", "custom", "flexi_fields"):
            continue
        current_key = aliases.get(key, key)
        current = before.get(current_key)
        if not _equivalent(current, value):
            changes[current_key] = {"before": current, "after": value}

    provided = payload.get("fields")
    if isinstance(provided, dict):
        current = _field_values(before)
        for name, value in provided.items():
            if isinstance(value, dict):
                value = value.get("value", value.get("raw"))
            if current.get(name) != value:
                changes[f"flexi_fields.{name}"] = {
                    "before": current.get(name),
                    "after": value,
                }

    return changes


def _entry_id(entry: Any) -> int | None:
    try:
        return int(entry.get("id"))
    except (AttributeError, TypeError, ValueError):
        return None


def _payload(values: dict[str, Any]) -> dict[str, Any]:
    return {key: value for key, value in values.items() if value is not None}


@server.tool(annotations=ToolAnnotations(readOnlyHint=True, openWorldHint=False))
def flexi_list_sites() -> dict[str, Any]:
    """List the configured FLEXIcontent sites and show the active one."""
    active = current_site()

    return {
        "active": active,
        "sites": [
            {
                "name": site.name,
                "label": site.label,
                "base_url": site.base_url,
                "read_only": site.read_only,
                "configured": site.configured,
                "active": site.name == active,
            }
            for site in _sites()
        ],
    }


@server.tool(annotations=ToolAnnotations(idempotentHint=True, openWorldHint=False))
def flexi_use_site(
    site: Annotated[str, Field(description="Site name (profile) to activate.", min_length=1)],
) -> dict[str, Any]:
    """Switch the active site. Later calls run on that site until it changes."""
    global _current_site
    available = {entry.name: entry for entry in _sites()}

    if site not in available:
        names = ", ".join(sorted(available)) or "none"
        raise ValueError(f"Unknown site {site!r}; available sites: {names}")

    info = available[site]
    if not info.configured:
        raise ValueError(f"Site {site!r} has no base_url configured")

    # Resolve the token before switching so a broken site never becomes active.
    config = get_config(site)
    _current_site = site

    return {
        "site": site,
        "label": config.label,
        "base_url": config.base_url,
        "read_only": config.read_only,
        "hint": "Call flexi_describe before writing: sites may use different structures.",
    }


def _entry_summary(entry: dict[str, Any]) -> dict[str, Any]:
    keys = (
        "operation_id", "site", "resource", "action", "id",
        "created_at", "status", "undo_of",
    )
    return {key: entry[key] for key in keys if entry.get(key) is not None}


def _entry_changes(entry: dict[str, Any]) -> dict[str, Any]:
    action = entry.get("action")
    before = entry.get("before") if isinstance(entry.get("before"), dict) else {}
    after = entry.get("after") if isinstance(entry.get("after"), dict) else {}
    before_attrs = before.get("attributes", {}) if isinstance(before, dict) else {}
    after_attrs = after.get("attributes", {}) if isinstance(after, dict) else {}

    if action == "update":
        changes = {
            key: {"before": before_attrs.get(key), "after": after_attrs.get(key)}
            for key in sorted(set(before_attrs) | set(after_attrs))
            if key != "flexi_fields" and before_attrs.get(key) != after_attrs.get(key)
        }

        before_fields = _field_values(before_attrs)
        after_fields = _field_values(after_attrs)
        for name in sorted(set(before_fields) | set(after_fields)):
            if before_fields.get(name) != after_fields.get(name):
                changes[f"flexi_fields.{name}"] = {
                    "before": before_fields.get(name),
                    "after": after_fields.get(name),
                }
        return changes
    if action in ("create", "upload"):
        changes = {key: True for key in sorted(after_attrs) if key != "flexi_fields"}
        changes.update(
            {f"flexi_fields.{name}": True for name in sorted(_field_values(after_attrs))}
        )
        return changes
    if action == "delete":
        changes = {key: True for key in sorted(before_attrs) if key != "flexi_fields"}
        changes.update(
            {f"flexi_fields.{name}": True for name in sorted(_field_values(before_attrs))}
        )
        return changes
    return {}


UNDO_ITEM_KEYS = (
    "title", "alias", "catid", "type_id", "state", "access", "language",
    "created_by", "created_by_alias", "ordering", "featured",
    "publish_up", "publish_down", "metakey", "metadesc", "note",
    "introtext", "fulltext", "tag_ids", "category_ids",
)

_VOLATILE_ATTRIBUTES = {
    "modified", "modified_by", "version", "hits", "checked_out",
    "checked_out_time", "slug", "type_name", "type_alias",
    "category_title", "category_alias", "author_name",
}


def _attributes(entry: Any) -> dict[str, Any]:
    if isinstance(entry, dict) and isinstance(entry.get("attributes"), dict):
        return entry["attributes"]
    return {}


def _field_values(attributes: dict[str, Any]) -> dict[str, Any]:
    fields = attributes.get("flexi_fields")
    if not isinstance(fields, dict):
        return {}
    return {
        name: data.get("value")
        for name, data in fields.items()
        if isinstance(data, dict) and data.get("value") is not None
    }


def _equivalent(left: Any, right: Any) -> bool:
    """Compare journaled values, ignoring the order of scalar id lists."""
    if left == right:
        return True
    if (
        isinstance(left, list)
        and isinstance(right, list)
        and all(not isinstance(value, (dict, list)) for value in [*left, *right])
    ):
        return sorted(left, key=str) == sorted(right, key=str)
    return False


def _conflict_keys(entry: dict[str, Any], current: dict[str, Any]) -> list[str]:
    """Attribute keys changed by someone else since the journaled operation."""
    recorded = _attributes(entry.get("after"))
    keys = [
        key for key, value in recorded.items()
        if key not in _VOLATILE_ATTRIBUTES
        and key != "flexi_fields"
        and key in current
        and not _equivalent(current[key], value)
    ]

    recorded_fields = _field_values(recorded)
    current_fields = _field_values(current)
    keys.extend(
        f"flexi_fields.{name}"
        for name, value in recorded_fields.items()
        if not _equivalent(current_fields.get(name), value)
    )
    return keys


def _undo_item_payload(entry: dict[str, Any]) -> dict[str, Any]:
    before = _attributes(entry.get("before"))
    after = _attributes(entry.get("after"))
    payload = {key: before[key] for key in UNDO_ITEM_KEYS if key in before}

    before_fields = _field_values(before)
    added_fields = [name for name in _field_values(after) if name not in before_fields]

    if before_fields or added_fields:
        fields = {name: {"value": value} for name, value in before_fields.items()}
        # The read API omits empty fields, so a field added by the update is
        # absent from the before snapshot: send an empty value to clear it.
        fields.update({name: {"value": ""} for name in added_fields})
        payload["flexi_fields"] = fields

    return payload


def _undo_taxonomy_payload(entry: dict[str, Any], resource: str) -> dict[str, Any]:
    allowed = TAXONOMY_SCHEMAS.get(resource, {}).get("allowed", [])
    before = _attributes(entry.get("before"))
    return {key: before[key] for key in allowed if key in before}


def _undo_plan(entry: dict[str, Any]) -> tuple[str, bool | str]:
    """Describe what an undo would do, and whether it is fully supported."""
    action = entry.get("action")
    resource = entry.get("resource")
    record_id = entry.get("id")
    site = entry.get("site")
    hard = bool((entry.get("extra") or {}).get("hard"))

    if resource == "item" and action == "create":
        return f"Soft delete item {record_id} on site {site!r}.", True
    if resource == "item" and action == "update":
        return f"Patch item {record_id} back to its journaled before state on site {site!r}.", True
    if resource == "item" and action == "delete":
        if hard:
            return (
                f"Item {record_id} was hard deleted on site {site!r}: its versions and "
                "relations are gone, so it cannot be restored in place.",
                False,
            )
        return f"Restore item {record_id} to its previous state on site {site!r}.", True
    if resource == "media":
        return (
            "Uploads cannot be undone: the API exposes no media deletion endpoint.",
            False,
        )
    if action == "create":
        return f"Delete the {resource} record {record_id} created on site {site!r}.", True
    if action == "update":
        return f"Patch the {resource} record {record_id} back to its before state on site {site!r}.", True
    if action == "delete":
        return (
            f"The deleted {resource} record {record_id} on site {site!r} cannot be "
            "restored from the journal.",
            False,
        )
    if action == "restore":
        return f"Record {record_id} was already restored on site {site!r}; nothing to undo.", False
    return "This operation is not reversible from the journal.", False


@server.tool(annotations=ToolAnnotations(readOnlyHint=True, openWorldHint=False))
def flexi_list_actions(
    site: Annotated[str | None, Field(description="Site to read (default: the active site).")] = None,
    all_sites: Annotated[bool, Field(description="Read the journal of every configured site.")] = False,
    limit: Annotated[int, Field(description="Maximum number of entries.", ge=1, le=100)] = 20,
) -> dict[str, Any]:
    """List recent write operations recorded in the journal, newest first."""
    config = get_config()
    target = None if all_sites else (site or current_site())
    entries = journal.list_entries(
        site=target,
        limit=limit,
        directory=config.journal_dir or None,
    )

    return {
        "site": current_site(),
        "entries": [_entry_summary(entry) for entry in entries],
    }


@server.tool(annotations=ToolAnnotations(readOnlyHint=True, openWorldHint=False))
def flexi_preview_undo(
    operation_id: Annotated[str, Field(description="Operation id returned by a write tool.", min_length=1)],
) -> dict[str, Any]:
    """Show what undoing a journaled operation would change, without writing."""
    config = get_config()
    entry = journal.get_entry(operation_id, directory=config.journal_dir or None)

    if entry is None:
        raise ValueError(f"Unknown operation id {operation_id!r}")

    plan, undoable = _undo_plan(entry)

    return {
        "site": current_site(),
        "operation_site": entry.get("site"),
        "operation_id": operation_id,
        "resource": entry.get("resource"),
        "action": entry.get("action"),
        "id": entry.get("id"),
        "created_at": entry.get("created_at"),
        "undoable": undoable,
        "plan": plan,
        "changes": _entry_changes(entry),
        "hint": "Nothing was written. Undo itself requires an explicit confirmation.",
    }


def _undo_item(
    client: FlexiClient,
    config: Config,
    entry: dict[str, Any],
    record_id: int,
    force: bool,
) -> tuple[str, Any, Any, dict[str, Any]]:
    """Apply the compensating write for one item operation."""
    action = entry.get("action")

    if action == "delete" and (entry.get("extra") or {}).get("hard"):
        raise ValueError(
            f"Item {record_id} was hard deleted; its versions and relations are gone, "
            "so it cannot be restored in place."
        )

    current = client.get_item(record_id).get("data")

    if not isinstance(current, dict):
        raise FlexiApiError(404, f"Item {record_id} no longer exists on site {config.profile!r}")

    current_attrs = _attributes(current)

    if action == "create":
        if int(current_attrs.get("state", 0)) == -2:
            raise ValueError(f"Item {record_id} is already in the trash")

        conflicts = _conflict_keys(entry, current_attrs)
        if conflicts and not force:
            raise ValueError(
                "Item changed since the journal entry ("
                + ", ".join(conflicts)
                + "). Use force=true to discard those changes."
            )

        response = client.request("PATCH", f"/items/{record_id}", payload={"state": -2})
        after = response.get("data") if isinstance(response, dict) else None
        return "delete", current, after, {"hard": False}

    if action == "update":
        conflicts = _conflict_keys(entry, current_attrs)
        if conflicts and not force:
            raise ValueError(
                "Item changed since the journal entry ("
                + ", ".join(conflicts)
                + "). Use force=true to overwrite those changes."
            )

        payload = _undo_item_payload(entry)
        if not payload:
            raise ValueError("The journal entry has no restorable attributes")

        response = client.request("PATCH", f"/items/{record_id}", payload=payload)
        after = response.get("data") if isinstance(response, dict) else None
        return "update", current, after, {"restored_keys": sorted(payload)}

    if action == "delete":
        target = _attributes(entry.get("before")).get("state")
        if not isinstance(target, int) or target < 0:
            target = _journaled_state_before_delete(config, record_id)

        if int(current_attrs.get("state", 0)) != -2 and not force:
            raise ValueError(
                f"Item {record_id} is not in the trash (state={current_attrs.get('state')}); "
                "use force=true to restore it anyway."
            )

        response = client.request("PATCH", f"/items/{record_id}", payload={"state": target})
        after = response.get("data") if isinstance(response, dict) else None
        return "restore", current, after, {"restored_state": target}

    raise ValueError(f"Action {action!r} is not undoable for items")


def _undo_taxonomy(
    client: FlexiClient,
    config: Config,
    entry: dict[str, Any],
    resource: str,
    record_id: int,
    force: bool,
) -> tuple[str, Any, Any, dict[str, Any]]:
    """Apply the compensating write for one taxonomy operation."""
    action = entry.get("action")

    if action == "create":
        client.request("DELETE", f"/{resource}/{record_id}")
        return "delete", None, None, {}

    if action == "update":
        current = client.get_resource(resource, record_id).get("data")

        if not isinstance(current, dict):
            raise FlexiApiError(404, f"{resource} record {record_id} no longer exists on site {config.profile!r}")

        conflicts = _conflict_keys(entry, _attributes(current))
        if conflicts and not force:
            raise ValueError(
                f"{resource} record {record_id} changed since the journal entry ("
                + ", ".join(conflicts)
                + "). Use force=true to overwrite those changes."
            )

        payload = _undo_taxonomy_payload(entry, resource)
        if not payload:
            raise ValueError("The journal entry has no restorable attributes")

        response = client.request("PATCH", f"/{resource}/{record_id}", payload=payload)
        after = response.get("data") if isinstance(response, dict) else None
        return "update", current, after, {"restored_keys": sorted(payload)}

    raise ValueError(f"Action {action!r} is not undoable for {resource}")


@server.tool(annotations=ToolAnnotations(destructiveHint=True, idempotentHint=False, openWorldHint=True))
def flexi_undo(
    operation_id: Annotated[str, Field(description="Operation id returned by a write tool.", min_length=1)],
    confirm: Annotated[bool, Field(description="Must be true to apply the undo.")] = False,
    force: Annotated[bool, Field(description="Undo even if the record changed since the journal entry.")] = False,
) -> dict[str, Any]:
    """Undo a journaled write on the site where it happened."""
    if confirm is not True:
        raise ValueError("Undo requires confirm=true")

    active = get_config()
    entry = journal.get_entry(operation_id, directory=active.journal_dir or None)

    if entry is None:
        raise ValueError(f"Unknown operation id {operation_id!r}")

    site = str(entry.get("site") or active.profile)
    config = get_config(site)

    if config.read_only:
        raise ValueError(f"Site {site!r} is read-only; undo is disabled")

    client = get_client(site)
    resource = entry.get("resource")
    action = entry.get("action")
    record_id = entry.get("id")

    if not isinstance(record_id, int) or record_id <= 0:
        raise ValueError(f"Operation {operation_id!r} has no record id to undo")

    if resource == "item":
        undo_action, before, after, details = _undo_item(client, config, entry, record_id, force)
    elif resource in TAXONOMY_SCHEMAS:
        undo_action, before, after, details = _undo_taxonomy(
            client, config, entry, resource, record_id, force
        )
    elif resource == "media":
        raise ValueError("Uploads cannot be undone: the API exposes no media deletion endpoint")
    else:
        raise ValueError(f"Resource {resource!r} cannot be undone")

    details = {"undo_of": operation_id, **details}
    new_operation_id = _journal(
        config,
        resource=resource,
        action=undo_action,
        id=record_id,
        before=before,
        after=after,
        undo_of=operation_id,
        extra=details,
    )

    return {
        "site": current_site(),
        "operation_site": site,
        "undone": operation_id,
        "resource": resource,
        "action": action,
        "id": record_id,
        "undo_action": undo_action,
        "details": details,
        "operation_id": new_operation_id,
    }


@server.tool(annotations=ToolAnnotations(readOnlyHint=True, openWorldHint=True))
def flexi_search_items(
    query: Annotated[str | None, Field(description="Search in item titles.")] = None,
    type_id: Annotated[int | None, Field(description="FLEXIcontent type id.")] = None,
    category_id: Annotated[int | None, Field(description="FLEXIcontent category id.")] = None,
    tag_id: Annotated[int | None, Field(description="FLEXIcontent tag id.")] = None,
    state: Annotated[int | None, Field(description="Publication state. Managers may use -5, -2, 0, 1.")] = None,
    author_id: Annotated[int | None, Field(description="Joomla author id.")] = None,
    access: Annotated[int | None, Field(description="Joomla access level.")] = None,
    language: Annotated[str | None, Field(description="Language tag, e.g. fr-FR.")] = None,
    field: Annotated[str | None, Field(description="Custom field name or id to filter on.")] = None,
    field_value: Annotated[str | None, Field(description="Value of the custom field filter.")] = None,
    field_match: Annotated[Literal["exact", "like"], Field(description="Custom field match mode.")] = "exact",
    ordering: Annotated[str | None, Field(description="API ordering column, e.g. a.created.")] = None,
    direction: Annotated[Literal["asc", "desc"], Field(description="Sort direction.")] = "asc",
    limit: Annotated[int, Field(description="Maximum number of items to return.")] = 20,
    offset: Annotated[int, Field(description="Number of items to skip.")] = 0,
) -> dict[str, Any]:
    """Search FLEXIcontent items and return a compact list."""
    limit, offset = _page(limit, offset)
    params: Params = []

    _add(params, "filter[search]", query)
    _add(params, "filter[type]", type_id)
    _add(params, "filter[category]", category_id)
    _add(params, "filter[tag]", tag_id)
    _add(params, "filter[state]", state)
    _add(params, "filter[author]", author_id)
    _add(params, "filter[access]", access)
    _add(params, "filter[language]", language)
    _add(params, "filter[field]", field)

    if field_value is not None:
        _add(params, "filter[field_value]", field_value)
        _add(params, "filter[field_match]", field_match)

    _add(params, "list[ordering]", ordering)
    if direction != "asc":
        _add(params, "list[direction]", direction)

    params.append(("page[limit]", limit))
    params.append(("page[offset]", offset))

    response = get_client().list_items(params)
    items = [compact_item(entry) for entry in response.get("data", []) if isinstance(entry, dict)]

    return {
        "site": _site_name(),
        "items": items,
        "count": len(items),
        "pagination": response.get("meta", {}).get("pagination"),
    }


@server.tool(annotations=ToolAnnotations(readOnlyHint=True, openWorldHint=True))
def flexi_get_item(
    id: Annotated[int, Field(description="FLEXIcontent item id.", ge=1)],
    include_fields: Annotated[bool, Field(description="Include custom flexi_fields values.")] = True,
) -> dict[str, Any]:
    """Get one FLEXIcontent item by id."""
    response = get_client().get_item(id)
    entry = response.get("data")

    if not isinstance(entry, dict):
        raise FlexiApiError(404, f"Item {id} was not found or is not visible")

    return {"site": _site_name(), "item": compact_item(entry, include_fields=include_fields)}


@server.tool(annotations=ToolAnnotations(readOnlyHint=True, openWorldHint=True))
def flexi_list_taxonomies(
    resource: Annotated[
        Literal["categories", "tags", "types", "fields"],
        Field(description="Taxonomy resource to list."),
    ],
    query: Annotated[str | None, Field(description="Search by name, label or alias.")] = None,
    state: Annotated[int | None, Field(description="Publication state.")] = None,
    parent_id: Annotated[int | None, Field(description="Parent category id (categories only).")] = None,
    level: Annotated[int | None, Field(description="Category level (categories only).")] = None,
    language: Annotated[str | None, Field(description="Language tag (categories only).")] = None,
    jtag: Annotated[int | None, Field(description="0/1 Joomla tag bridge filter (tags only).")] = None,
    core: Annotated[int, Field(description="0 custom fields only, 1 core fields only (fields only).")] = 0,
    type_id: Annotated[int | None, Field(description="Fields attached to this type id (fields only).")] = None,
    include_form: Annotated[bool, Field(description="Include form_* pseudo-fields (fields only).")] = False,
    limit: Annotated[int, Field(description="Maximum number of records to return.")] = 50,
    offset: Annotated[int, Field(description="Number of records to skip.")] = 0,
) -> dict[str, Any]:
    """List FLEXIcontent categories, tags, types or fields."""
    limit, offset = _page(limit, offset)
    params: Params = []

    _add(params, "filter[search]", query)
    _add(params, "filter[state]", state)

    if resource == "categories":
        _add(params, "filter[parent_id]", parent_id)
        _add(params, "filter[level]", level)
        _add(params, "filter[language]", language)
    elif resource == "tags":
        _add(params, "filter[jtag]", jtag)
    elif resource == "fields":
        _add(params, "filter[core]", core)
        _add(params, "filter[form]", 1 if include_form else 0)
        _add(params, "filter[type]", type_id)

    params.append(("page[limit]", limit))
    params.append(("page[offset]", offset))

    response = get_client().list_resource(resource, params)
    entries = [
        compact_taxonomy(resource, entry)
        for entry in response.get("data", [])
        if isinstance(entry, dict)
    ]

    return {
        "site": _site_name(),
        "resource": resource,
        "entries": entries,
        "count": len(entries),
    }


@server.tool(annotations=ToolAnnotations(readOnlyHint=True, openWorldHint=True))
def flexi_describe(
    kind: Annotated[
        Literal["write", "fields", "types", "categories", "taxonomies"],
        Field(description="Which schema bundle to return."),
    ] = "write",
) -> dict[str, Any]:
    """Return ids and schemas needed to build FLEXIcontent write payloads."""
    if kind == "taxonomies":
        return {
            "site": _site_name(),
            "kind": kind,
            "taxonomies": TAXONOMY_SCHEMAS,
            "note": (
                "Pass the attributes object to flexi_create_taxonomy or "
                "flexi_update_taxonomy. Unknown attributes are ignored by the API."
            ),
        }

    client = get_client()
    limit = get_config().max_limit
    result: dict[str, Any] = {"kind": kind, "site": _site_name()}

    if kind in ("write", "types"):
        response = client.list_resource("types", [("page[limit]", limit)])
        result["types"] = [compact_taxonomy("types", e) for e in response.get("data", [])]

    if kind in ("write", "categories"):
        response = client.list_resource("categories", [("page[limit]", limit)])
        result["categories"] = [compact_taxonomy("categories", e) for e in response.get("data", [])]

    if kind in ("write", "fields"):
        response = client.list_resource(
            "fields",
            [("filter[core]", 0), ("filter[form]", 0), ("page[limit]", limit)],
        )
        result["fields"] = [compact_taxonomy("fields", e) for e in response.get("data", [])]

    result["note"] = (
        "Use FLEXIcontent ids for type_id, catid, categories and tags. "
        "Custom fields are passed by field name in the 'fields' object."
    )
    return result


@server.tool(annotations=ToolAnnotations(idempotentHint=False, openWorldHint=True))
def flexi_create_item(
    title: Annotated[str, Field(description="Item title. Required.", min_length=1)],
    catid: Annotated[int, Field(description="Main FLEXIcontent category id. Required.", ge=1)],
    type_id: Annotated[int, Field(description="FLEXIcontent type id. Required.", ge=1)],
    alias: Annotated[str | None, Field(description="URL alias.")] = None,
    state: Annotated[int | None, Field(description="Publication state.")] = None,
    access: Annotated[int | None, Field(description="Joomla access level.")] = None,
    language: Annotated[str | None, Field(description="Language tag.")] = None,
    created_by: Annotated[int | None, Field(description="Joomla author id.")] = None,
    tags: Annotated[list[int] | None, Field(description="FLEXIcontent tag ids.")] = None,
    categories: Annotated[list[int] | None, Field(description="Additional FLEXIcontent category ids.")] = None,
    fields: Annotated[dict[str, Any] | None, Field(description="Custom field values keyed by field name.")] = None,
    text: Annotated[str | None, Field(description="Body text; split into introtext/fulltext by FLEXIcontent.")] = None,
    introtext: Annotated[str | None, Field(description="Introductory text.")] = None,
    fulltext: Annotated[str | None, Field(description="Text after the readmore marker.")] = None,
    metakey: Annotated[str | None, Field(description="Meta keywords.")] = None,
    metadesc: Annotated[str | None, Field(description="Meta description.")] = None,
    note: Annotated[str | None, Field(description="Admin note.")] = None,
    publish_up: Annotated[str | None, Field(description="Publication start date.")] = None,
    publish_down: Annotated[str | None, Field(description="Publication end date.")] = None,
    featured: Annotated[int | None, Field(description="Featured flag.")] = None,
    site: Annotated[str | None, Field(description="Target site (required when several sites are configured).", min_length=1)] = None,
    dry_run: Annotated[bool, Field(description="Validate and show what would be written, without writing.")] = False,
) -> dict[str, Any]:
    """Create a FLEXIcontent item."""
    config = _write_config(site)

    if not title.strip():
        raise ValueError("title must not be empty")
    if catid <= 0 or type_id <= 0:
        raise ValueError("catid and type_id must be greater than zero")

    payload = _payload({
        "title": title.strip(),
        "catid": catid,
        "type_id": type_id,
        "alias": alias,
        "state": state,
        "access": access,
        "language": language,
        "created_by": created_by,
        "tags": tags,
        "categories": categories,
        "fields": fields,
        "text": text,
        "introtext": introtext,
        "fulltext": fulltext,
        "metakey": metakey,
        "metadesc": metadesc,
        "note": note,
        "publish_up": publish_up,
        "publish_down": publish_down,
        "featured": featured,
    })

    if dry_run:
        return {
            "site": config.profile,
            "dry_run": True,
            "would_create": {
                "resource": "item",
                "title": title.strip(),
                "catid": catid,
                "type_id": type_id,
            },
            "payload": payload,
            "hint": "Nothing was written. Call again without dry_run to apply.",
        }

    response = get_client(config.profile).request("POST", "/items", payload=payload)
    entry = response.get("data") if isinstance(response, dict) else None

    if not isinstance(entry, dict):
        raise FlexiApiError(201, "Item was created but the API returned no representation")

    operation_id = _journal(
        config,
        resource="item",
        action="create",
        id=_entry_id(entry),
        after=entry,
    )

    return {
        "site": config.profile,
        "created": compact_item(entry, include_fields=True),
        "operation_id": operation_id,
    }


def _resolve_field_id(client: FlexiClient, field_name: str) -> int:
    response = client.list_resource(
        "fields",
        [("filter[search]", field_name), ("page[limit]", 100)],
    )

    for entry in response.get("data", []):
        attrs = entry.get("attributes", {}) if isinstance(entry, dict) else {}
        if str(attrs.get("name", "")) == field_name or str(attrs.get("label", "")) == field_name:
            return int(attrs["id"])

    raise ValueError(f"FLEXIcontent field {field_name!r} was not found")


@server.tool(annotations=ToolAnnotations(idempotentHint=False, openWorldHint=True))
def flexi_upload_file(
    filename: Annotated[str | None, Field(description="Original file name with extension. Derived from content_path when omitted.")] = None,
    content_base64: Annotated[str | None, Field(description="Base64-encoded file content.")] = None,
    content_path: Annotated[str | None, Field(description="Local file path to upload.")] = None,
    field_id: Annotated[int | None, Field(description="Target FLEXIcontent field id, for field-specific limits and storage.", ge=1)] = None,
    field_name: Annotated[str | None, Field(description="Target field name or label, resolved through the fields API.")] = None,
    item_id: Annotated[int | None, Field(description="Item id owning the value. Required for folder-mode image fields.", ge=1)] = None,
    secure: Annotated[bool | None, Field(description="Store in secure uploads (true) or public medias (false); DB-mode image fields only.")] = None,
    alt: Annotated[str | None, Field(description="Alternative text for image fields.")] = None,
    description: Annotated[str | None, Field(description="Description stored on the FLEXIcontent file record.")] = None,
    site: Annotated[str | None, Field(description="Target site (required when several sites are configured).", min_length=1)] = None,
    dry_run: Annotated[bool, Field(description="Validate and show what would be uploaded, without writing.")] = False,
) -> dict[str, Any]:
    """Upload an image or file into FLEXIcontent storage."""
    config = _write_config(site)

    if (content_base64 is None) == (content_path is None):
        raise ValueError("Provide exactly one of content_base64 or content_path")

    if content_path is not None:
        source = Path(content_path).expanduser()

        if not source.is_file():
            raise ValueError(f"File not found: {content_path}")

        filename = filename or source.name
        content_base64 = base64.b64encode(source.read_bytes()).decode("ascii")
    elif not filename:
        raise ValueError("filename is required when uploading content_base64")

    if not filename or not filename.strip():
        raise ValueError("filename must not be empty")

    if field_id is not None and field_name:
        raise ValueError("Provide either field_id or field_name, not both")

    client = get_client(config.profile)

    if field_id is None and field_name:
        field_id = _resolve_field_id(client, field_name)

    payload = _payload({
        "filename": filename.strip(),
        "content_base64": content_base64,
        "field_id": field_id,
        "item_id": item_id,
        "secure": secure,
        "alt": alt,
        "description": description,
    })

    if dry_run:
        return {
            "site": config.profile,
            "dry_run": True,
            "would_upload": {
                "filename": filename.strip(),
                "field_id": field_id,
                "item_id": item_id,
                "secure": secure,
                "alt": alt,
                "description": description,
            },
            "hint": "Nothing was uploaded. Call again without dry_run to apply.",
        }

    response = client.request("POST", "/media", payload=payload)
    entry = response.get("data") if isinstance(response, dict) else None

    if not isinstance(entry, dict):
        raise FlexiApiError(201, "File was uploaded but the API returned no representation")

    attrs = entry.get("attributes", {})
    uploaded = {key: attrs[key] for key in (
        "id", "filename", "original_name", "extension", "size", "mime_type",
        "secure", "storage", "url", "field_id", "field_type", "field_value",
    ) if key in attrs}

    return {
        "site": config.profile,
        "uploaded": uploaded,
        "field_value": attrs.get("field_value"),
        "operation_id": _journal(
            config,
            resource="media",
            action="upload",
            id=_entry_id(entry),
            after=entry,
        ),
        "hint": "Use field_value in flexi_create_item/flexi_update_item fields.",
    }


@server.tool(annotations=ToolAnnotations(idempotentHint=True, openWorldHint=True))
def flexi_update_item(
    id: Annotated[int, Field(description="FLEXIcontent item id.", ge=1)],
    title: Annotated[str | None, Field(description="New title.")] = None,
    catid: Annotated[int | None, Field(description="New main FLEXIcontent category id.", ge=1)] = None,
    alias: Annotated[str | None, Field(description="New URL alias.")] = None,
    state: Annotated[int | None, Field(description="New publication state.")] = None,
    access: Annotated[int | None, Field(description="New Joomla access level.")] = None,
    language: Annotated[str | None, Field(description="New language tag.")] = None,
    tags: Annotated[list[int] | None, Field(description="Replace all FLEXIcontent tag ids.")] = None,
    categories: Annotated[list[int] | None, Field(description="Replace additional category ids.")] = None,
    fields: Annotated[dict[str, Any] | None, Field(description="Custom field values to change.")] = None,
    text: Annotated[str | None, Field(description="New body text.")] = None,
    introtext: Annotated[str | None, Field(description="New introtext.")] = None,
    fulltext: Annotated[str | None, Field(description="New fulltext.")] = None,
    metakey: Annotated[str | None, Field(description="New meta keywords.")] = None,
    metadesc: Annotated[str | None, Field(description="New meta description.")] = None,
    note: Annotated[str | None, Field(description="New admin note.")] = None,
    publish_up: Annotated[str | None, Field(description="New publication start date.")] = None,
    publish_down: Annotated[str | None, Field(description="New publication end date.")] = None,
    featured: Annotated[int | None, Field(description="New featured flag.")] = None,
    site: Annotated[str | None, Field(description="Target site (required when several sites are configured).", min_length=1)] = None,
    dry_run: Annotated[bool, Field(description="Show the diff without applying the update.")] = False,
) -> dict[str, Any]:
    """Partially update a FLEXIcontent item."""
    config = _write_config(site)

    payload = _payload({
        "title": title,
        "catid": catid,
        "alias": alias,
        "state": state,
        "access": access,
        "language": language,
        "tags": tags,
        "categories": categories,
        "fields": fields,
        "text": text,
        "introtext": introtext,
        "fulltext": fulltext,
        "metakey": metakey,
        "metadesc": metadesc,
        "note": note,
        "publish_up": publish_up,
        "publish_down": publish_down,
        "featured": featured,
    })

    if not payload:
        raise ValueError("At least one field must be provided for an update")

    client = get_client(config.profile)
    before_response = client.get_item(id)
    before_entry = before_response.get("data")
    before = compact_item(before_entry, include_fields=True) if isinstance(before_entry, dict) else None

    if dry_run:
        if not isinstance(before_entry, dict):
            raise FlexiApiError(404, f"Item {id} was not found or is not visible")
        return {
            "site": config.profile,
            "dry_run": True,
            "would_update": id,
            "changes": _payload_changes(_attributes(before_entry), payload),
            "hint": "Nothing was written. Call again without dry_run to apply.",
        }

    response = client.request("PATCH", f"/items/{id}", payload=payload)
    entry = response.get("data") if isinstance(response, dict) else None
    after = compact_item(entry, include_fields=True) if isinstance(entry, dict) else None

    operation_id = _journal(
        config,
        resource="item",
        action="update",
        id=id,
        before=before_entry,
        after=entry,
    )

    return {"site": config.profile, "before": before, "after": after, "operation_id": operation_id}


@server.tool(annotations=ToolAnnotations(destructiveHint=True, idempotentHint=True, openWorldHint=True))
def flexi_delete_item(
    id: Annotated[int, Field(description="FLEXIcontent item id.", ge=1)],
    confirm: Annotated[bool, Field(description="Must be true to confirm deletion.")] = False,
    hard: Annotated[bool, Field(description="Permanently delete. Irreversible, and the item cannot be restored.")] = False,
    site: Annotated[str | None, Field(description="Target site (required when several sites are configured).", min_length=1)] = None,
    dry_run: Annotated[bool, Field(description="Show what would be deleted, without writing.")] = False,
) -> dict[str, Any]:
    """Move an item to the trash, or hard delete it when hard=true."""
    config = _write_config(site)

    if not dry_run and confirm is not True:
        raise ValueError("Deletion requires confirm=true")

    client = get_client(config.profile)
    before_response = client.get_item(id)
    before_entry = before_response.get("data")
    before = compact_item(before_entry) if isinstance(before_entry, dict) else None

    if dry_run:
        if not isinstance(before_entry, dict):
            raise FlexiApiError(404, f"Item {id} was not found or is not visible")
        return {
            "site": config.profile,
            "dry_run": True,
            "would_delete": id,
            "hard": bool(hard),
            "item": before,
            "warning": (
                "Hard delete is permanent: versions, relations and custom fields are purged."
                if hard
                else "The item will be moved to the trash (state=-2) and can be restored."
            ),
            "hint": "Nothing was written. Call again with dry_run=false and confirm=true to apply.",
        }

    if hard:
        LOGGER.warning("Hard delete of item %s on site %s", id, config.profile)
        client.request("DELETE", f"/items/{id}")
        after = None
        key = "deleted"
    else:
        response = client.request("PATCH", f"/items/{id}", payload={"state": -2})
        after = response.get("data") if isinstance(response, dict) else None
        key = "trashed"

    operation_id = _journal(
        config,
        resource="item",
        action="delete",
        id=id,
        before=before_entry,
        after=after,
        extra={"hard": bool(hard)},
    )

    result = {
        "site": config.profile,
        key: id,
        "before": before,
        "hard": bool(hard),
        "operation_id": operation_id,
    }
    if hard:
        result["warning"] = "Hard delete is permanent and cannot be undone."
    return result


def _journaled_state_before_delete(config: Config, item_id: int) -> int:
    """Recover the publication state an item had before its last soft delete."""
    entries = journal.list_entries(
        site=config.profile,
        limit=200,
        directory=config.journal_dir or None,
    )

    for entry in entries:
        if (
            entry.get("resource") != "item"
            or entry.get("action") != "delete"
            or entry.get("id") != item_id
            or (entry.get("extra") or {}).get("hard")
        ):
            continue

        state = _attributes(entry.get("before")).get("state")
        if isinstance(state, int) and state >= 0:
            return state
    return 1


@server.tool(annotations=ToolAnnotations(idempotentHint=True, openWorldHint=True))
def flexi_restore_item(
    id: Annotated[int, Field(description="FLEXIcontent item id.", ge=1)],
    state: Annotated[int | None, Field(description="Target state (default: the state before the soft delete, else 1).")] = None,
    site: Annotated[str | None, Field(description="Target site (required when several sites are configured).", min_length=1)] = None,
    dry_run: Annotated[bool, Field(description="Show what would be restored, without writing.")] = False,
) -> dict[str, Any]:
    """Restore an item from the trash to its previous publication state."""
    config = _write_config(site)
    client = get_client(config.profile)
    before_response = client.get_item(id)
    before_entry = before_response.get("data")

    if not isinstance(before_entry, dict):
        raise FlexiApiError(404, f"Item {id} was not found or is not visible")

    current_state = _attributes(before_entry).get("state")
    if int(current_state if current_state is not None else 0) != -2:
        raise ValueError(f"Item {id} is not in the trash (state={current_state})")

    if state is not None and state < 0:
        raise ValueError(f"Invalid target state {state}: use 0 (unpublished), 1 (published) or 2 (archived)")

    target = state if state is not None else _journaled_state_before_delete(config, id)

    if dry_run:
        return {
            "site": config.profile,
            "dry_run": True,
            "would_restore": id,
            "from_state": current_state,
            "state": target,
            "hint": "Nothing was written. Call again without dry_run to apply.",
        }

    response = client.request("PATCH", f"/items/{id}", payload={"state": target})
    entry = response.get("data") if isinstance(response, dict) else None

    operation_id = _journal(
        config,
        resource="item",
        action="restore",
        id=id,
        before=before_entry,
        after=entry,
        extra={"restored_state": target},
    )

    return {
        "site": config.profile,
        "restored": id,
        "state": target,
        "operation_id": operation_id,
    }


@server.tool(annotations=ToolAnnotations(readOnlyHint=True, openWorldHint=True))
def flexi_get_taxonomy(
    resource: Annotated[
        TaxonomyResource,
        Field(description="Taxonomy resource to read."),
    ],
    id: Annotated[int, Field(description="FLEXIcontent record id.", ge=1)],
) -> dict[str, Any]:
    """Get one type, field, category or tag by id."""
    response = get_client().get_resource(resource, id)
    entry = response.get("data") if isinstance(response, dict) else None

    if not isinstance(entry, dict):
        raise FlexiApiError(404, f"{resource} record {id} was not found or is not visible")

    return {"site": _site_name(), "resource": resource, "entry": compact_taxonomy(resource, entry)}


def _taxonomy_payload(
    resource: TaxonomyResource,
    attributes: dict[str, Any],
    require_schema: bool,
) -> dict[str, Any]:
    values = {key: value for key, value in attributes.items() if value is not None}

    if not values:
        raise ValueError("At least one attribute must be provided")

    schema = TAXONOMY_SCHEMAS[resource]

    if require_schema:
        singular = {
            "categories": "category",
            "tags": "tag",
            "types": "type",
            "fields": "field",
        }[resource]

        for key in schema["required"]:
            if key not in values or values[key] in (None, ""):
                raise ValueError(f"{key} is required to create a {singular}")

    return values


@server.tool(annotations=ToolAnnotations(idempotentHint=False, openWorldHint=True))
def flexi_create_taxonomy(
    resource: Annotated[
        TaxonomyResource,
        Field(description="Taxonomy resource to create."),
    ],
    attributes: Annotated[
        dict[str, Any],
        Field(description="Attributes to create; see flexi_describe(kind='taxonomies')."),
    ],
    site: Annotated[str | None, Field(description="Target site (required when several sites are configured).", min_length=1)] = None,
    dry_run: Annotated[bool, Field(description="Validate and show what would be created, without writing.")] = False,
) -> dict[str, Any]:
    """Create a FLEXIcontent type, field, category or tag."""
    config = _write_config(site)

    payload = _taxonomy_payload(resource, attributes, require_schema=True)

    if dry_run:
        return {
            "site": config.profile,
            "dry_run": True,
            "would_create": {"resource": resource},
            "payload": payload,
            "hint": "Nothing was written. Call again without dry_run to apply.",
        }

    response = get_client(config.profile).request("POST", f"/{resource}", payload=payload)
    entry = response.get("data") if isinstance(response, dict) else None

    if not isinstance(entry, dict):
        raise FlexiApiError(201, f"{resource} record was created but no representation was returned")

    operation_id = _journal(
        config,
        resource=resource,
        action="create",
        id=_entry_id(entry),
        after=entry,
    )

    return {
        "site": config.profile,
        "created": compact_taxonomy(resource, entry),
        "operation_id": operation_id,
    }


@server.tool(annotations=ToolAnnotations(idempotentHint=True, openWorldHint=True))
def flexi_update_taxonomy(
    resource: Annotated[
        TaxonomyResource,
        Field(description="Taxonomy resource to update."),
    ],
    id: Annotated[int, Field(description="FLEXIcontent record id.", ge=1)],
    attributes: Annotated[
        dict[str, Any],
        Field(description="Attributes to change; omitted attributes keep their current value."),
    ],
    site: Annotated[str | None, Field(description="Target site (required when several sites are configured).", min_length=1)] = None,
    dry_run: Annotated[bool, Field(description="Show the diff without applying the update.")] = False,
) -> dict[str, Any]:
    """Partially update a FLEXIcontent type, field, category or tag."""
    config = _write_config(site)

    payload = _taxonomy_payload(resource, attributes, require_schema=False)
    client = get_client(config.profile)

    before_response = client.get_resource(resource, id)
    before_entry = before_response.get("data")
    before = compact_taxonomy(resource, before_entry) if isinstance(before_entry, dict) else None

    if dry_run:
        if not isinstance(before_entry, dict):
            raise FlexiApiError(404, f"{resource} record {id} was not found or is not visible")
        return {
            "site": config.profile,
            "dry_run": True,
            "would_update": {"resource": resource, "id": id},
            "changes": _payload_changes(_attributes(before_entry), payload),
            "hint": "Nothing was written. Call again without dry_run to apply.",
        }

    response = client.request("PATCH", f"/{resource}/{id}", payload=payload)
    entry = response.get("data") if isinstance(response, dict) else None

    return {
        "site": config.profile,
        "before": before,
        "after": compact_taxonomy(resource, entry) if isinstance(entry, dict) else None,
        "operation_id": _journal(
            config,
            resource=resource,
            action="update",
            id=id,
            before=before_entry,
            after=entry,
        ),
    }


@server.tool(annotations=ToolAnnotations(destructiveHint=True, idempotentHint=True, openWorldHint=True))
def flexi_delete_taxonomy(
    resource: Annotated[
        TaxonomyResource,
        Field(description="Taxonomy resource to delete."),
    ],
    id: Annotated[int, Field(description="FLEXIcontent record id.", ge=1)],
    confirm: Annotated[bool, Field(description="Must be true to confirm deletion.")] = False,
    site: Annotated[str | None, Field(description="Target site (required when several sites are configured).", min_length=1)] = None,
    dry_run: Annotated[bool, Field(description="Show what would be deleted, without writing.")] = False,
) -> dict[str, Any]:
    """Delete a FLEXIcontent type, field, category or tag. Requires confirm=true."""
    config = _write_config(site)

    if not dry_run and confirm is not True:
        raise ValueError("Deletion requires confirm=true")

    client = get_client(config.profile)
    before_response = client.get_resource(resource, id)
    before_entry = before_response.get("data")
    before = compact_taxonomy(resource, before_entry) if isinstance(before_entry, dict) else None

    if dry_run:
        if not isinstance(before_entry, dict):
            raise FlexiApiError(404, f"{resource} record {id} was not found or is not visible")
        return {
            "site": config.profile,
            "dry_run": True,
            "would_delete": {"resource": resource, "id": id},
            "record": before,
            "warning": "Taxonomy deletion is permanent and cannot be undone.",
            "hint": "Nothing was written. Call again with dry_run=false and confirm=true to apply.",
        }

    LOGGER.warning("Deleting %s record %s on site %s", resource, id, config.profile)
    client.request("DELETE", f"/{resource}/{id}")

    operation_id = _journal(
        config,
        resource=resource,
        action="delete",
        id=id,
        before=before_entry,
    )

    return {
        "site": config.profile,
        "deleted": id,
        "resource": resource,
        "before": before,
        "warning": "Taxonomy deletion is permanent and cannot be undone.",
        "operation_id": operation_id,
    }


def main(argv: list[str] | None = None) -> None:
    """Parse the CLI, load the configuration and run the MCP server."""
    args = build_parser().parse_args(argv)
    logging.basicConfig(level=getattr(logging, args.log_level))

    if getattr(args, "list_sites", False):
        for site in Config.list_sites(cli=config_overrides(args)):
            flags = []
            if site.is_default:
                flags.append("default")
            if site.read_only:
                flags.append("read-only")
            if not site.configured:
                flags.append("missing base_url")
            suffix = f"  [{', '.join(flags)}]" if flags else ""
            print(f"{site.name}\t{site.label}\t{site.base_url}{suffix}")
        return

    config = Config.load(cli=config_overrides(args))
    set_config(config)

    LOGGER.info(
        "Starting FLEXIcontent MCP server (site=%s, transport=%s)",
        config.profile,
        config.transport,
    )
    LOGGER.info(
        "Write journal: %s",
        config.journal_dir or journal.default_directory(),
    )

    if config.transport == "stdio":
        server.run(transport="stdio")
        return

    server.settings.host = config.host
    server.settings.port = config.port

    security = server.settings.transport_security
    if security is not None:
        if config.allowed_hosts:
            security.allowed_hosts = list(config.allowed_hosts)
        if config.allowed_origins:
            security.allowed_origins = list(config.allowed_origins)
        if config.host not in ("127.0.0.1", "localhost", "::1") and not config.allowed_hosts:
            security.allowed_hosts = [f"{config.host}:*", "localhost:*", "127.0.0.1:*"]
            LOGGER.warning(
                "HTTP server bound to %s; configure allowed_hosts or put it behind "
                "an authenticated reverse proxy",
                config.host,
            )

    LOGGER.info(
        "MCP endpoint: http://%s:%s/mcp",
        config.host,
        config.port,
    )
    server.run(transport=config.transport)


if __name__ == "__main__":
    main()
