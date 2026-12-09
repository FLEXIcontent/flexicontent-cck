"""Append-only journal of FLEXIcontent write operations.

Each site gets its own JSONL file under ``~/.local/state/flexicontent-mcp/
journal`` (override with ``FLEXI_JOURNAL_DIR`` or ``--journal-dir``). An entry
stores the complete before/after representations returned by the API so a later
undo can target the right site, even after switching sites.

The journal is best effort: a write is never failed because journaling failed,
but the error is logged and no operation id is returned.
"""

from __future__ import annotations

import json
import logging
import os
import re
import secrets
import tempfile
from contextlib import contextmanager
from dataclasses import asdict, dataclass, field
from datetime import datetime, timedelta, timezone
from pathlib import Path
from typing import Any, Iterator

try:  # POSIX locking; the API server runs on Linux/macOS in practice.
    import fcntl
except ImportError:  # pragma: no cover - Windows
    fcntl = None  # type: ignore[assignment]

LOGGER = logging.getLogger("flexicontent_mcp.journal")

DEFAULT_MAX_ENTRIES = 1000
DEFAULT_MAX_DAYS = 30

_SAFE_NAME = re.compile(r"[^A-Za-z0-9_.-]+")


@dataclass(frozen=True)
class JournalEntry:
    """One recorded write operation."""

    operation_id: str
    site: str
    resource: str
    action: str
    created_at: str
    id: int | None = None
    before: Any = None
    after: Any = None
    status: str = "applied"
    undo_of: str | None = None
    extra: dict[str, Any] = field(default_factory=dict)

    def as_dict(self) -> dict[str, Any]:
        return asdict(self)


def default_directory() -> Path:
    """Resolve the journal directory."""
    from_env = os.environ.get("FLEXI_JOURNAL_DIR")
    if from_env:
        return Path(from_env).expanduser()

    xdg = os.environ.get("XDG_STATE_HOME")
    base = Path(xdg).expanduser() if xdg else Path.home() / ".local" / "state"
    return base / "flexicontent-mcp" / "journal"


def site_path(site: str, directory: Path | str | None = None) -> Path:
    """Path of the journal file of one site."""
    root = Path(directory).expanduser() if directory else default_directory()
    safe = _SAFE_NAME.sub("_", site).strip("._") or "default"
    return root / f"{safe}.jsonl"


def new_operation_id(now: datetime | None = None) -> str:
    """Build a sortable, unique operation id."""
    stamp = (now or datetime.now(timezone.utc)).strftime("%Y%m%dT%H%M%S")
    return f"op_{stamp}_{secrets.token_hex(3)}"


def record(
    *,
    site: str,
    resource: str,
    action: str,
    id: int | None = None,
    before: Any = None,
    after: Any = None,
    undo_of: str | None = None,
    extra: dict[str, Any] | None = None,
    directory: Path | str | None = None,
    max_entries: int = DEFAULT_MAX_ENTRIES,
    max_days: int = DEFAULT_MAX_DAYS,
) -> JournalEntry:
    """Append one operation to the site journal and prune old entries."""
    entry = JournalEntry(
        operation_id=new_operation_id(),
        site=site,
        resource=resource,
        action=action,
        created_at=datetime.now(timezone.utc).isoformat(timespec="microseconds"),
        id=id,
        before=before,
        after=after,
        undo_of=undo_of,
        extra=extra or {},
    )

    path = site_path(site, directory)
    path.parent.mkdir(parents=True, exist_ok=True)

    with _locked(path):
        with path.open("a", encoding="utf-8") as handle:
            handle.write(json.dumps(entry.as_dict(), ensure_ascii=False) + "\n")
        _prune(path, max_entries=max_entries, max_days=max_days)

    return entry


def list_entries(
    *,
    site: str | None = None,
    limit: int = 20,
    directory: Path | str | None = None,
) -> list[dict[str, Any]]:
    """Return the latest entries, newest first (all sites when site is None)."""
    if limit < 1:
        raise ValueError("limit must be at least 1")

    root = Path(directory).expanduser() if directory else default_directory()
    if site is not None:
        paths = [site_path(site, root)]
    else:
        paths = sorted(root.glob("*.jsonl")) if root.is_dir() else []

    entries: list[dict[str, Any]] = []
    for path in paths:
        entries.extend(_read_entries(path))

    entries.sort(key=lambda item: (str(item.get("created_at", "")), str(item.get("operation_id", ""))), reverse=True)
    return entries[:limit]


def get_entry(
    operation_id: str,
    *,
    site: str | None = None,
    directory: Path | str | None = None,
) -> dict[str, Any] | None:
    """Find one entry by its operation id (all sites when site is None)."""
    if site is not None:
        candidates = list_entries(site=site, limit=DEFAULT_MAX_ENTRIES, directory=directory)
    else:
        candidates = list_entries(limit=DEFAULT_MAX_ENTRIES * 10, directory=directory)

    for entry in candidates:
        if entry.get("operation_id") == operation_id:
            return entry
    return None


def _read_entries(path: Path) -> list[dict[str, Any]]:
    entries: list[dict[str, Any]] = []
    try:
        with path.open("r", encoding="utf-8") as handle:
            for line in handle:
                line = line.strip()
                if not line:
                    continue
                try:
                    entry = json.loads(line)
                except json.JSONDecodeError:
                    LOGGER.warning("Skipping an invalid journal line in %s", path)
                    continue
                if isinstance(entry, dict):
                    entries.append(entry)
    except FileNotFoundError:
        return []
    except OSError as exc:
        LOGGER.warning("Cannot read journal %s: %s", path, exc)
        return []
    return entries


def _prune(path: Path, *, max_entries: int, max_days: int) -> None:
    """Drop entries older than max_days, then keep the last max_entries."""
    entries = _read_entries(path)
    if not entries:
        return

    cutoff = datetime.now(timezone.utc) - timedelta(days=max_days)
    kept = []
    for entry in entries:
        try:
            created = datetime.fromisoformat(str(entry.get("created_at")))
        except ValueError:
            kept.append(entry)
            continue
        if created.tzinfo is None:
            created = created.replace(tzinfo=timezone.utc)
        if created >= cutoff:
            kept.append(entry)

    if max_entries > 0:
        kept = kept[-max_entries:]

    if len(kept) == len(entries):
        return

    handle = tempfile.NamedTemporaryFile(
        "w",
        encoding="utf-8",
        dir=path.parent,
        prefix=path.name + ".",
        suffix=".tmp",
        delete=False,
    )
    try:
        with handle:
            for entry in kept:
                handle.write(json.dumps(entry, ensure_ascii=False) + "\n")
        os.replace(handle.name, path)
    except OSError as exc:
        LOGGER.warning("Cannot prune journal %s: %s", path, exc)
        try:
            os.unlink(handle.name)
        except OSError:
            pass


@contextmanager
def _locked(path: Path) -> Iterator[None]:
    """Serialize journal writers with a side-car lock file."""
    lock_path = path.with_name(path.name + ".lock")
    lock_path.parent.mkdir(parents=True, exist_ok=True)

    with lock_path.open("a", encoding="utf-8") as handle:
        if fcntl is not None:
            fcntl.flock(handle.fileno(), fcntl.LOCK_EX)
        try:
            yield
        finally:
            if fcntl is not None:
                fcntl.flock(handle.fileno(), fcntl.LOCK_UN)
