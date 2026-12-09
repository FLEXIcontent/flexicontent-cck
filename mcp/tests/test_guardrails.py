from __future__ import annotations

import os
import tempfile
import unittest
from pathlib import Path
from unittest.mock import Mock, patch

from flexicontent_mcp import journal, server
from flexicontent_mcp.config import Config, SiteInfo

CONFIG_TOML = (
    'default_profile = "dev"\n'
    '[profiles.dev]\n'
    'label = "Développement"\n'
    'base_url = "https://dev.test/api"\n'
    '[profiles.client-a]\n'
    'label = "Client A"\n'
    'base_url = "https://a.test/api"\n'
)

ITEM = {"id": "151", "attributes": {"id": 151, "state": 1, "title": "Maison", "catid": 24}}


class GuardrailTests(unittest.TestCase):
    def setUp(self) -> None:
        self.addCleanup(self._reset)
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.dir = Path(self.tmp.name)

        config_path = self.dir / "config.toml"
        config_path.write_text(CONFIG_TOML, encoding="utf-8")
        env = patch.dict(os.environ, {"FLEXI_CONFIG": str(config_path)}, clear=True)
        env.start()
        self.addCleanup(env.stop)

        self.clients = {"dev": Mock(), "client-a": Mock()}
        self.configs = {
            name: Config(
                base_url=f"https://{name}.test/api",
                token=f"{name}-token",
                profile=name,
                journal_dir=str(self.dir),
            )
            for name in self.clients
        }

        config_patch = patch.object(
            server, "get_config", side_effect=lambda name=None: self.configs[name or "dev"]
        )
        config_patch.start()
        self.addCleanup(config_patch.stop)

        client_patch = patch.object(
            server, "get_client", side_effect=lambda name=None: self.clients[name or "dev"]
        )
        client_patch.start()
        self.addCleanup(client_patch.stop)

    @staticmethod
    def _reset() -> None:
        server._active_config = None
        server._current_site = None
        server._config_cache.clear()
        server._client_for.cache_clear()

    def _journal_entries(self, site: str) -> list[dict[str, object]]:
        return journal.list_entries(site=site, directory=self.dir)

    # -- explicit site ---------------------------------------------------

    def test_a_write_without_site_is_refused_with_several_sites(self) -> None:
        with self.assertRaisesRegex(ValueError, "explicit site"):
            server.flexi_create_item("Maison", 24, 11)

        with self.assertRaisesRegex(ValueError, "explicit site"):
            server.flexi_update_item(151, title="Autre")

        with self.assertRaisesRegex(ValueError, "explicit site"):
            server.flexi_delete_item(151, confirm=True, dry_run=True)

        for client in self.clients.values():
            client.request.assert_not_called()

    def test_an_explicit_site_routes_the_write_and_the_journal(self) -> None:
        client = self.clients["client-a"]
        client.get_item.return_value = {"data": ITEM}
        client.request.return_value = {
            "data": {"id": "151", "attributes": {**ITEM["attributes"], "title": "Autre"}}
        }

        result = server.flexi_update_item(151, title="Autre", site="client-a")

        self.assertEqual(result["site"], "client-a")
        client.request.assert_called_once_with("PATCH", "/items/151", payload={"title": "Autre"})
        self.clients["dev"].request.assert_not_called()
        self.assertEqual(self._journal_entries("client-a")[0]["action"], "update")
        self.assertEqual(self._journal_entries("dev"), [])

    def test_a_single_site_still_allows_an_implicit_write(self) -> None:
        single = SiteInfo(name="dev", label="Développement", configured=True, is_default=True)

        with patch.object(server, "_sites", return_value=[single]):
            client = self.clients["dev"]
            client.request.return_value = {"data": {"id": "5"}}

            result = server.flexi_create_item("Maison", 24, 11)

        self.assertEqual(result["site"], "dev")
        client.request.assert_called_once()

    def test_a_read_only_site_refuses_the_write(self) -> None:
        read_only = Config(
            base_url="https://a.test/api",
            token="a-token",
            profile="client-a",
            read_only=True,
            journal_dir=str(self.dir),
        )

        with patch.object(server, "get_config", return_value=read_only):
            with self.assertRaisesRegex(ValueError, "read-only"):
                server.flexi_update_item(151, title="Autre", site="client-a")

        self.clients["client-a"].request.assert_not_called()

    # -- dry run ---------------------------------------------------------

    def test_dry_run_update_returns_a_diff_without_writing(self) -> None:
        client = self.clients["client-a"]
        client.get_item.return_value = {
            "data": {
                "id": "151",
                "attributes": {
                    **ITEM["attributes"],
                    "tag_ids": [3],
                    "flexi_fields": {"color": {"value": "red"}},
                },
            }
        }

        result = server.flexi_update_item(
            151,
            title="Autre",
            catid=27,
            tags=[4, 3],
            fields={"color": "blue"},
            site="client-a",
            dry_run=True,
        )

        self.assertIs(result["dry_run"], True)
        self.assertEqual(result["changes"]["title"], {"before": "Maison", "after": "Autre"})
        self.assertEqual(result["changes"]["catid"], {"before": 24, "after": 27})
        self.assertEqual(
            result["changes"]["tag_ids"],
            {"before": [3], "after": [4, 3]},
        )
        self.assertEqual(
            result["changes"]["flexi_fields.color"],
            {"before": "red", "after": "blue"},
        )
        client.request.assert_not_called()
        self.assertEqual(self._journal_entries("client-a"), [])

    def test_dry_run_delete_needs_no_confirmation_and_writes_nothing(self) -> None:
        client = self.clients["client-a"]
        client.get_item.return_value = {"data": ITEM}

        result = server.flexi_delete_item(151, hard=True, site="client-a", dry_run=True)

        self.assertIs(result["dry_run"], True)
        self.assertEqual(result["would_delete"], 151)
        self.assertIn("permanent", result["warning"])
        client.request.assert_not_called()
        self.assertEqual(self._journal_entries("client-a"), [])

    def test_dry_run_soft_delete_shows_the_trash_warning(self) -> None:
        client = self.clients["client-a"]
        client.get_item.return_value = {"data": ITEM}

        result = server.flexi_delete_item(151, site="client-a", dry_run=True)

        self.assertIn("trash", result["warning"])
        client.request.assert_not_called()

    def test_dry_run_create_taxonomy_shows_the_payload(self) -> None:
        client = self.clients["client-a"]

        result = server.flexi_create_taxonomy(
            "tags",
            {"name": "Urgent"},
            site="client-a",
            dry_run=True,
        )

        self.assertEqual(result["payload"]["name"], "Urgent")
        client.request.assert_not_called()

    def test_dry_run_update_taxonomy_returns_a_diff(self) -> None:
        client = self.clients["client-a"]
        client.get_resource.return_value = {
            "data": {"id": "8", "attributes": {"id": 8, "name": "Ancien", "published": 1}}
        }

        result = server.flexi_update_taxonomy(
            "tags", 8, {"name": "Nouveau"}, site="client-a", dry_run=True
        )

        self.assertEqual(result["changes"]["name"], {"before": "Ancien", "after": "Nouveau"})
        client.request.assert_not_called()

    def test_dry_run_delete_taxonomy_writes_nothing(self) -> None:
        client = self.clients["client-a"]
        client.get_resource.return_value = {
            "data": {"id": "8", "attributes": {"id": 8, "name": "Urgent", "published": 1}}
        }

        result = server.flexi_delete_taxonomy("tags", 8, site="client-a", dry_run=True)

        self.assertIn("cannot be undone", result["warning"])
        client.request.assert_not_called()

    def test_dry_run_upload_does_not_send_the_content(self) -> None:
        client = self.clients["client-a"]

        result = server.flexi_upload_file(
            filename="note.txt",
            content_base64="aGk=",
            site="client-a",
            dry_run=True,
        )

        self.assertEqual(result["would_upload"]["filename"], "note.txt")
        self.assertNotIn("content_base64", result)
        client.request.assert_not_called()

    def test_dry_run_restore_shows_the_target_state(self) -> None:
        client = self.clients["client-a"]
        client.get_item.return_value = {
            "data": {"id": "151", "attributes": {"id": 151, "state": -2, "title": "Maison"}}
        }

        result = server.flexi_restore_item(151, site="client-a", dry_run=True)

        self.assertEqual(result["from_state"], -2)
        self.assertEqual(result["state"], 1)
        client.request.assert_not_called()
        self.assertEqual(self._journal_entries("client-a"), [])

    # -- reinforced confirmations ---------------------------------------

    def test_hard_delete_warns_that_it_is_permanent(self) -> None:
        client = self.clients["client-a"]
        client.get_item.return_value = {"data": ITEM}

        result = server.flexi_delete_item(151, confirm=True, hard=True, site="client-a")

        self.assertIn("cannot be undone", result["warning"])
        client.request.assert_called_once_with("DELETE", "/items/151")

    def test_soft_delete_stays_reversible(self) -> None:
        client = self.clients["client-a"]
        client.get_item.return_value = {"data": ITEM}
        client.request.return_value = {
            "data": {"id": "151", "attributes": {**ITEM["attributes"], "state": -2}}
        }

        result = server.flexi_delete_item(151, confirm=True, site="client-a")

        self.assertEqual(result["trashed"], 151)
        client.request.assert_called_once_with("PATCH", "/items/151", payload={"state": -2})


if __name__ == "__main__":
    unittest.main()
