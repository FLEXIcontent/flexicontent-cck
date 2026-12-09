from __future__ import annotations

import os
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

from flexicontent_mcp import server
from flexicontent_mcp.config import Config

CONFIG_TOML = (
    'default_profile = "dev"\n'
    '[profiles.dev]\n'
    'label = "Développement DDEV"\n'
    'base_url = "https://dev.test/api"\n'
    'token_env = "DEV_TOKEN"\n'
    '[profiles.client-a]\n'
    'label = "Client A"\n'
    'base_url = "https://a.test/api"\n'
    'token_env = "A_TOKEN"\n'
    '[profiles.broken]\n'
    'base_url = "https://broken.test/api"\n'
    'token_env = "MISSING_TOKEN"\n'
)


class SiteSwitchTests(unittest.TestCase):
    def setUp(self) -> None:
        self.addCleanup(self._reset)
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        path = Path(self.tmp.name) / "config.toml"
        path.write_text(CONFIG_TOML, encoding="utf-8")

        env = patch.dict(os.environ, {
            "FLEXI_CONFIG": str(path),
            "DEV_TOKEN": "dev-token",
            "A_TOKEN": "a-token",
        }, clear=True)
        env.start()
        self.addCleanup(env.stop)

    @staticmethod
    def _reset() -> None:
        server._active_config = None
        server._current_site = None
        server._config_cache.clear()
        server._client_for.cache_clear()

    def test_default_site_is_the_active_one(self) -> None:
        server.set_config(Config.load())

        listing = server.flexi_list_sites()

        self.assertEqual(listing["active"], "dev")
        self.assertEqual([site["name"] for site in listing["sites"]], ["dev", "broken", "client-a"])
        self.assertTrue(listing["sites"][0]["active"])
        self.assertEqual(listing["sites"][2]["label"], "Client A")

    def test_use_site_switches_and_isolates_clients(self) -> None:
        server.set_config(Config.load())
        dev_client = server.get_client()

        switched = server.flexi_use_site("client-a")

        self.assertEqual(switched["site"], "client-a")
        self.assertEqual(switched["base_url"], "https://a.test/api")
        self.assertEqual(server.current_site(), "client-a")
        self.assertEqual(server.get_config().token, "a-token")

        client_a = server.get_client()
        self.assertIsNot(client_a, dev_client)
        self.assertEqual(client_a.config.base_url, "https://a.test/api")
        self.assertEqual(dev_client.config.base_url, "https://dev.test/api")

    def test_switching_back_reuses_the_previous_client(self) -> None:
        server.set_config(Config.load())
        dev_client = server.get_client()

        server.flexi_use_site("client-a")
        server.flexi_use_site("dev")

        self.assertIs(server.get_client(), dev_client)

    def test_unknown_site_is_rejected(self) -> None:
        server.set_config(Config.load())

        with self.assertRaisesRegex(ValueError, "available sites"):
            server.flexi_use_site("nope")

        self.assertEqual(server.current_site(), "dev")

    def test_broken_token_keeps_the_previous_site(self) -> None:
        server.set_config(Config.load())

        with self.assertRaisesRegex(RuntimeError, "MISSING_TOKEN"):
            server.flexi_use_site("broken")

        self.assertEqual(server.current_site(), "dev")

    def test_responses_include_the_site(self) -> None:
        server.set_config(Config.load())

        result = server.flexi_describe(kind="taxonomies")

        self.assertEqual(result["site"], "dev")


if __name__ == "__main__":
    unittest.main()
