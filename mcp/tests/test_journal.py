from __future__ import annotations

import json
import tempfile
import unittest
from datetime import datetime, timedelta, timezone
from pathlib import Path
from unittest.mock import Mock, patch

from flexicontent_mcp import journal, server
from flexicontent_mcp.config import Config

TEST_CONFIG = Config(
    base_url="https://example.test/api/index.php/v1/flexicontent",
    token="test-token",
    read_only=False,
    verify_ssl=True,
    timeout=5.0,
    max_limit=25,
    journal_dir=tempfile.mkdtemp(prefix="flexi-mcp-test-journal-"),
)


class JournalTests(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.dir = Path(self.tmp.name)

    def test_record_and_list_are_newest_first(self) -> None:
        first = journal.record(
            site="client-a", resource="item", action="create", id=1,
            after={"id": "1"}, directory=self.dir,
        )
        second = journal.record(
            site="client-a", resource="item", action="update", id=1,
            before={"id": "1"}, after={"id": "1", "title": "B"}, directory=self.dir,
        )

        entries = journal.list_entries(directory=self.dir)

        self.assertEqual([entry["operation_id"] for entry in entries], [second.operation_id, first.operation_id])
        self.assertEqual(entries[0]["action"], "update")
        self.assertEqual(entries[0]["before"], {"id": "1"})

    def test_operation_id_is_sortable_and_unique(self) -> None:
        ids = {journal.new_operation_id() for _ in range(50)}
        self.assertEqual(len(ids), 50)
        self.assertRegex(next(iter(ids)), r"^op_\d{8}T\d{6}_[0-9a-f]{6}$")

    def test_list_can_filter_by_site(self) -> None:
        journal.record(site="dev", resource="item", action="create", id=1, directory=self.dir)
        journal.record(site="client-a", resource="item", action="create", id=2, directory=self.dir)

        dev_only = journal.list_entries(site="dev", directory=self.dir)
        everything = journal.list_entries(directory=self.dir)

        self.assertEqual(len(dev_only), 1)
        self.assertEqual(dev_only[0]["site"], "dev")
        self.assertEqual(len(everything), 2)

    def test_get_entry_finds_the_right_site(self) -> None:
        entry = journal.record(
            site="client-a", resource="item", action="delete", id=9,
            before={"id": "9"}, directory=self.dir,
        )

        found = journal.get_entry(entry.operation_id, directory=self.dir)

        self.assertIsNotNone(found)
        self.assertEqual(found["site"], "client-a")
        self.assertIsNone(journal.get_entry("op_missing", directory=self.dir))

    def test_retention_keeps_the_last_entries(self) -> None:
        for item_id in range(5):
            journal.record(
                site="dev", resource="item", action="create", id=item_id,
                directory=self.dir, max_entries=2,
            )

        entries = journal.list_entries(site="dev", directory=self.dir, limit=10)

        self.assertEqual([entry["id"] for entry in entries], [4, 3])

    def test_retention_drops_old_entries(self) -> None:
        path = journal.site_path("dev", self.dir)
        path.parent.mkdir(parents=True, exist_ok=True)
        old = {
            "operation_id": "op_old",
            "site": "dev",
            "resource": "item",
            "action": "create",
            "id": 1,
            "created_at": (datetime.now(timezone.utc) - timedelta(days=90)).isoformat(),
        }
        path.write_text(json.dumps(old) + "\n", encoding="utf-8")

        journal.record(
            site="dev", resource="item", action="create", id=2,
            directory=self.dir, max_days=30,
        )

        entries = journal.list_entries(site="dev", directory=self.dir, limit=10)

        self.assertEqual([entry["id"] for entry in entries], [2])

    def test_invalid_lines_are_skipped(self) -> None:
        journal.record(site="dev", resource="item", action="create", id=1, directory=self.dir)
        path = journal.site_path("dev", self.dir)
        with path.open("a", encoding="utf-8") as handle:
            handle.write("not json\n")

        entries = journal.list_entries(site="dev", directory=self.dir)

        self.assertEqual(len(entries), 1)

    def test_site_name_cannot_escape_the_journal_directory(self) -> None:
        path = journal.site_path("../../etc", self.dir)
        self.assertEqual(path.parent, self.dir)


class JournalToolTests(unittest.TestCase):
    def setUp(self) -> None:
        self.addCleanup(self._reset)
        server._active_config = TEST_CONFIG
        server._current_site = TEST_CONFIG.profile
        server._config_cache.clear()
        server._client_for.cache_clear()

    @staticmethod
    def _reset() -> None:
        server._active_config = None
        server._current_site = None
        server._config_cache.clear()
        server._client_for.cache_clear()

    def _entry(self, item_id: int, catid: int) -> dict[str, object]:
        return {
            "id": str(item_id),
            "attributes": {"id": item_id, "title": "Item", "catid": catid},
        }

    def test_update_is_journaled_and_can_be_previewed(self) -> None:
        client = Mock()
        client.get_item.return_value = {"data": self._entry(151, 24)}
        client.request.return_value = {"data": self._entry(151, 27)}

        with (
            patch("flexicontent_mcp.server.get_config", return_value=TEST_CONFIG),
            patch("flexicontent_mcp.server.get_client", return_value=client),
        ):
            result = server.flexi_update_item(151, catid=27)
            actions = server.flexi_list_actions()
            preview = server.flexi_preview_undo(result["operation_id"])

        self.assertIsNotNone(result["operation_id"])
        self.assertEqual(actions["entries"][0]["operation_id"], result["operation_id"])
        self.assertEqual(preview["action"], "update")
        self.assertEqual(preview["site"], "default")
        self.assertEqual(preview["operation_site"], "default")
        self.assertIs(preview["undoable"], True)
        self.assertEqual(preview["changes"]["catid"], {"before": 24, "after": 27})

    def test_delete_is_journaled(self) -> None:
        client = Mock()
        client.get_item.return_value = {"data": self._entry(151, 24)}

        with (
            patch("flexicontent_mcp.server.get_config", return_value=TEST_CONFIG),
            patch("flexicontent_mcp.server.get_client", return_value=client),
        ):
            result = server.flexi_delete_item(151, confirm=True)
            actions = server.flexi_list_actions()

        self.assertEqual(actions["entries"][0]["operation_id"], result["operation_id"])
        self.assertEqual(actions["entries"][0]["action"], "delete")

    def test_unknown_operation_id_is_rejected(self) -> None:
        with patch("flexicontent_mcp.server.get_config", return_value=TEST_CONFIG):
            with self.assertRaisesRegex(ValueError, "Unknown operation id"):
                server.flexi_preview_undo("op_missing")


if __name__ == "__main__":
    unittest.main()
