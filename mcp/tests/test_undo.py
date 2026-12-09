from __future__ import annotations

import tempfile
import unittest
from pathlib import Path
from unittest.mock import Mock, patch

from flexicontent_mcp import journal, server
from flexicontent_mcp.config import Config


def _entry(item_id: int, state: int = 1, **attributes: object) -> dict[str, object]:
    attrs = {"id": item_id, "state": state, **attributes}
    return {"id": str(item_id), "attributes": attrs}


class UndoTests(unittest.TestCase):
    def setUp(self) -> None:
        self.addCleanup(self._reset)
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.dir = Path(self.tmp.name)
        self.config = Config(
            base_url="https://dev.test/api",
            token="dev-token",
            profile="dev",
            journal_dir=str(self.dir),
        )
        server._active_config = self.config
        server._current_site = "dev"

    @staticmethod
    def _reset() -> None:
        server._active_config = None
        server._current_site = None
        server._config_cache.clear()
        server._client_for.cache_clear()

    def _configs(self, *, site: str = "dev") -> dict[str, Config]:
        config = self.config if site == "dev" else Config(
            base_url=f"https://{site}.test/api",
            token=f"{site}-token",
            profile=site,
            journal_dir=str(self.dir),
        )
        return {"dev": self.config, site: config}

    def _patches(self, client: Mock, site: str = "dev"):
        configs = self._configs(site=site)
        return (
            patch.object(server, "get_config", side_effect=lambda name=None: configs[name or "dev"]),
            patch.object(server, "get_client", side_effect=lambda name=None: client),
        )

    # -- deletes ---------------------------------------------------------

    def test_soft_delete_is_the_default(self) -> None:
        before = _entry(151, title="Maison")
        client = Mock()
        client.get_item.return_value = {"data": before}
        client.request.return_value = {"data": _entry(151, state=-2, title="Maison")}

        get_config, get_client = self._patches(client)
        with get_config, get_client:
            result = server.flexi_delete_item(151, confirm=True)

        client.request.assert_called_once_with("PATCH", "/items/151", payload={"state": -2})
        self.assertEqual(result["trashed"], 151)
        self.assertIs(result["hard"], False)

        stored = journal.list_entries(site="dev", directory=self.dir)
        self.assertEqual(stored[0]["action"], "delete")
        self.assertFalse(stored[0]["extra"]["hard"])

    def test_hard_delete_is_explicit_and_not_undoable(self) -> None:
        before = _entry(151, title="Maison")
        client = Mock()
        client.get_item.return_value = {"data": before}

        get_config, get_client = self._patches(client)
        with get_config, get_client:
            result = server.flexi_delete_item(151, confirm=True, hard=True)
            preview = server.flexi_preview_undo(result["operation_id"])

        client.request.assert_called_once_with("DELETE", "/items/151")
        self.assertEqual(result["deleted"], 151)
        self.assertIs(result["hard"], True)
        self.assertIs(preview["undoable"], False)
        self.assertIn("hard deleted", preview["plan"])

    def test_restore_uses_the_state_journaled_before_the_soft_delete(self) -> None:
        journal.record(
            site="dev",
            resource="item",
            action="delete",
            id=151,
            before=_entry(151, state=0, title="Brouillon"),
            after=_entry(151, state=-2, title="Brouillon"),
            extra={"hard": False},
            directory=self.dir,
        )
        client = Mock()
        client.get_item.return_value = {"data": _entry(151, state=-2, title="Brouillon")}
        client.request.return_value = {"data": _entry(151, state=0, title="Brouillon")}

        get_config, get_client = self._patches(client)
        with get_config, get_client:
            result = server.flexi_restore_item(151)

        client.request.assert_called_once_with("PATCH", "/items/151", payload={"state": 0})
        self.assertEqual(result["state"], 0)

    def test_restore_rejects_an_item_that_is_not_trashed(self) -> None:
        client = Mock()
        client.get_item.return_value = {"data": _entry(151, state=1)}

        get_config, get_client = self._patches(client)
        with get_config, get_client:
            with self.assertRaisesRegex(ValueError, "not in the trash"):
                server.flexi_restore_item(151)

        client.request.assert_not_called()

    def test_restore_rejects_an_invalid_target_state(self) -> None:
        client = Mock()
        client.get_item.return_value = {"data": _entry(151, state=-2)}

        get_config, get_client = self._patches(client)
        with get_config, get_client:
            with self.assertRaisesRegex(ValueError, "Invalid target state"):
                server.flexi_restore_item(151, state=-2)

        client.request.assert_not_called()

    # -- undo ------------------------------------------------------------

    def test_undo_requires_confirmation(self) -> None:
        with patch.object(server, "get_client") as get_client:
            with self.assertRaisesRegex(ValueError, "confirm=true"):
                server.flexi_undo("op_x")
            get_client.assert_not_called()

    def test_undo_update_restores_the_before_snapshot(self) -> None:
        before = _entry(
            151,
            title="Ancien",
            catid=24,
            flexi_fields={"color": {"value": "red"}},
        )
        after = _entry(
            151,
            title="Nouveau",
            catid=27,
            flexi_fields={"color": {"value": "blue"}},
        )
        client = Mock()
        client.get_item.return_value = {"data": before}
        client.request.return_value = {"data": after}

        get_config, get_client = self._patches(client)
        with get_config, get_client:
            result = server.flexi_update_item(151, title="Nouveau", catid=27)
            operation_id = result["operation_id"]

            client.get_item.return_value = {"data": after}
            client.request.return_value = {"data": before}
            undone = server.flexi_undo(operation_id, confirm=True)

        payload = client.request.call_args.kwargs["payload"]
        self.assertEqual(payload["title"], "Ancien")
        self.assertEqual(payload["catid"], 24)
        self.assertEqual(payload["flexi_fields"], {"color": {"value": "red"}})
        self.assertEqual(undone["undo_action"], "update")
        self.assertEqual(undone["undone"], operation_id)

        stored = journal.list_entries(site="dev", directory=self.dir)
        self.assertEqual(stored[0]["undo_of"], operation_id)

    def test_undo_update_refuses_to_overwrite_a_later_change(self) -> None:
        recorded = journal.record(
            site="dev",
            resource="item",
            action="update",
            id=151,
            before=_entry(151, title="Ancien"),
            after=_entry(151, title="Nouveau"),
            directory=self.dir,
        )
        client = Mock()
        client.get_item.return_value = {"data": _entry(151, title="Encore autre")}

        get_config, get_client = self._patches(client)
        with get_config, get_client:
            with self.assertRaisesRegex(ValueError, "force=true"):
                server.flexi_undo(recorded.operation_id, confirm=True)

        client.request.assert_not_called()

        client.request.return_value = {"data": _entry(151, title="Ancien")}
        with get_config, get_client:
            result = server.flexi_undo(recorded.operation_id, confirm=True, force=True)

        self.assertEqual(result["undo_action"], "update")
        self.assertEqual(client.request.call_args.kwargs["payload"]["title"], "Ancien")

    def test_undo_create_soft_deletes_the_new_item(self) -> None:
        created = journal.record(
            site="dev",
            resource="item",
            action="create",
            id=200,
            after=_entry(200, title="Nouveau"),
            directory=self.dir,
        )
        client = Mock()
        client.get_item.return_value = {"data": _entry(200, title="Nouveau")}
        client.request.return_value = {"data": _entry(200, state=-2, title="Nouveau")}

        get_config, get_client = self._patches(client)
        with get_config, get_client:
            result = server.flexi_undo(created.operation_id, confirm=True)

        client.request.assert_called_once_with("PATCH", "/items/200", payload={"state": -2})
        self.assertEqual(result["undo_action"], "delete")

    def test_undo_create_refuses_to_discard_later_changes(self) -> None:
        created = journal.record(
            site="dev",
            resource="item",
            action="create",
            id=200,
            after=_entry(200, title="Nouveau"),
            directory=self.dir,
        )
        client = Mock()
        client.get_item.return_value = {"data": _entry(200, title="Modifie")}

        get_config, get_client = self._patches(client)
        with get_config, get_client:
            with self.assertRaisesRegex(ValueError, "force=true"):
                server.flexi_undo(created.operation_id, confirm=True)

        client.request.assert_not_called()

    def test_undo_soft_delete_restores_the_item(self) -> None:
        deleted = journal.record(
            site="dev",
            resource="item",
            action="delete",
            id=151,
            before=_entry(151, state=0, title="Brouillon"),
            after=_entry(151, state=-2, title="Brouillon"),
            extra={"hard": False},
            directory=self.dir,
        )
        client = Mock()
        client.get_item.return_value = {"data": _entry(151, state=-2, title="Brouillon")}
        client.request.return_value = {"data": _entry(151, state=0, title="Brouillon")}

        get_config, get_client = self._patches(client)
        with get_config, get_client:
            result = server.flexi_undo(deleted.operation_id, confirm=True)

        client.request.assert_called_once_with("PATCH", "/items/151", payload={"state": 0})
        self.assertEqual(result["undo_action"], "restore")

    def test_undo_ignores_the_order_of_id_lists(self) -> None:
        recorded = journal.record(
            site="dev",
            resource="item",
            action="update",
            id=151,
            before=_entry(151, title="Ancien", tag_ids=[3, 2]),
            after=_entry(151, title="Nouveau", tag_ids=[2, 3]),
            directory=self.dir,
        )
        client = Mock()
        client.get_item.return_value = {"data": _entry(151, title="Nouveau", tag_ids=[3, 2])}
        client.request.return_value = {"data": _entry(151, title="Ancien", tag_ids=[3, 2])}

        get_config, get_client = self._patches(client)
        with get_config, get_client:
            result = server.flexi_undo(recorded.operation_id, confirm=True)

        self.assertEqual(result["undo_action"], "update")
        self.assertEqual(client.request.call_args.kwargs["payload"]["tag_ids"], [3, 2])

    def test_undo_clears_a_custom_field_added_by_the_update(self) -> None:
        recorded = journal.record(
            site="dev",
            resource="item",
            action="update",
            id=151,
            before=_entry(151, title="Item"),
            after=_entry(151, title="Item", flexi_fields={"color": {"value": "blue"}}),
            directory=self.dir,
        )
        client = Mock()
        client.get_item.return_value = {
            "data": _entry(151, title="Item", flexi_fields={"color": {"value": "blue"}})
        }
        client.request.return_value = {"data": _entry(151, title="Item")}

        get_config, get_client = self._patches(client)
        with get_config, get_client:
            server.flexi_undo(recorded.operation_id, confirm=True)

        payload = client.request.call_args.kwargs["payload"]
        self.assertEqual(payload["flexi_fields"], {"color": {"value": ""}})

    def test_undo_hard_delete_is_rejected(self) -> None:
        deleted = journal.record(
            site="dev",
            resource="item",
            action="delete",
            id=151,
            before=_entry(151),
            extra={"hard": True},
            directory=self.dir,
        )

        with self.assertRaisesRegex(ValueError, "hard deleted"):
            server.flexi_undo(deleted.operation_id, confirm=True)

    def test_undo_of_a_media_upload_is_rejected(self) -> None:
        upload = journal.record(
            site="dev",
            resource="media",
            action="upload",
            id=42,
            after={"id": "42"},
            directory=self.dir,
        )

        with self.assertRaisesRegex(ValueError, "cannot be undone"):
            server.flexi_undo(upload.operation_id, confirm=True)

    def test_undo_targets_the_site_of_the_operation(self) -> None:
        recorded = journal.record(
            site="client-a",
            resource="item",
            action="update",
            id=151,
            before=_entry(151, title="Ancien"),
            after=_entry(151, title="Nouveau"),
            directory=self.dir,
        )
        client = Mock()
        client.get_item.return_value = {"data": _entry(151, title="Nouveau")}
        client.request.return_value = {"data": _entry(151, title="Ancien")}

        get_config, get_client = self._patches(client, site="client-a")
        with get_config, get_client:
            result = server.flexi_undo(recorded.operation_id, confirm=True)

        self.assertEqual(result["operation_site"], "client-a")
        self.assertEqual(result["site"], "dev")
        payload = client.request.call_args.kwargs["payload"]
        self.assertEqual(payload["title"], "Ancien")

        client_a_entries = journal.list_entries(site="client-a", directory=self.dir)
        self.assertEqual(client_a_entries[0]["undo_of"], recorded.operation_id)
        self.assertEqual(journal.list_entries(site="dev", directory=self.dir), [])

    def test_undo_uses_the_target_site_read_only_flag(self) -> None:
        recorded = journal.record(
            site="client-a",
            resource="item",
            action="update",
            id=151,
            directory=self.dir,
        )
        read_only = Config(
            base_url="https://a.test/api",
            token="a-token",
            profile="client-a",
            read_only=True,
            journal_dir=str(self.dir),
        )

        with patch.object(server, "get_config", side_effect=lambda name=None: read_only if name == "client-a" else self.config):
            with self.assertRaisesRegex(ValueError, "read-only"):
                server.flexi_undo(recorded.operation_id, confirm=True)

    # -- taxonomies ------------------------------------------------------

    def test_undo_taxonomy_create_deletes_the_record(self) -> None:
        created = journal.record(
            site="dev",
            resource="tags",
            action="create",
            id=8,
            after={"id": "8", "attributes": {"id": 8, "name": "Neuf"}},
            directory=self.dir,
        )
        client = Mock()

        get_config, get_client = self._patches(client)
        with get_config, get_client:
            result = server.flexi_undo(created.operation_id, confirm=True)

        client.request.assert_called_once_with("DELETE", "/tags/8")
        self.assertEqual(result["undo_action"], "delete")

    def test_undo_taxonomy_update_patches_the_before_attributes(self) -> None:
        updated = journal.record(
            site="dev",
            resource="tags",
            action="update",
            id=8,
            before={"id": "8", "attributes": {"id": 8, "name": "Ancien", "alias": "ancien", "published": 1}},
            after={"id": "8", "attributes": {"id": 8, "name": "Nouveau", "alias": "nouveau", "published": 1}},
            directory=self.dir,
        )
        client = Mock()
        client.get_resource.return_value = {
            "data": {"id": "8", "attributes": {"id": 8, "name": "Nouveau", "alias": "nouveau", "published": 1}}
        }
        client.request.return_value = {
            "data": {"id": "8", "attributes": {"id": 8, "name": "Ancien", "alias": "ancien", "published": 1}}
        }

        get_config, get_client = self._patches(client)
        with get_config, get_client:
            result = server.flexi_undo(updated.operation_id, confirm=True)

        payload = client.request.call_args.kwargs["payload"]
        self.assertEqual(payload["name"], "Ancien")
        self.assertEqual(payload["alias"], "ancien")
        self.assertEqual(result["undo_action"], "update")

    # -- preview ---------------------------------------------------------

    def test_preview_lists_changed_custom_fields(self) -> None:
        recorded = journal.record(
            site="dev",
            resource="item",
            action="update",
            id=151,
            before=_entry(151, flexi_fields={"color": {"value": "red"}}),
            after=_entry(151, flexi_fields={"color": {"value": "blue"}}),
            directory=self.dir,
        )

        with patch.object(server, "get_config", return_value=self.config):
            preview = server.flexi_preview_undo(recorded.operation_id)

        self.assertEqual(
            preview["changes"]["flexi_fields.color"],
            {"before": "red", "after": "blue"},
        )

    def test_preview_of_an_unknown_operation_is_rejected(self) -> None:
        with patch.object(server, "get_config", return_value=self.config):
            with self.assertRaisesRegex(ValueError, "Unknown operation id"):
                server.flexi_preview_undo("op_missing")


if __name__ == "__main__":
    unittest.main()
