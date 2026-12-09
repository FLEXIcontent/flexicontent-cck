from __future__ import annotations

import base64
import tempfile
import unittest
from pathlib import Path
from unittest.mock import Mock, patch

from flexicontent_mcp.api import FlexiApiError, FlexiClient, _message_from_body
from flexicontent_mcp.config import Config
from flexicontent_mcp.server import (
    TAXONOMY_SCHEMAS,
    _page,
    flexi_create_taxonomy,
    flexi_delete_item,
    flexi_delete_taxonomy,
    flexi_describe,
    flexi_search_items,
    flexi_update_item,
    flexi_update_taxonomy,
    flexi_upload_file,
)

TEST_CONFIG = Config(
    base_url="https://example.test/api/index.php/v1/flexicontent",
    token="test-token",
    read_only=False,
    verify_ssl=True,
    timeout=5.0,
    max_limit=25,
    journal_dir=tempfile.mkdtemp(prefix="flexi-mcp-test-journal-"),
)


class PageTests(unittest.TestCase):
    def test_limit_is_clamped_and_offset_is_kept(self) -> None:
        with patch("flexicontent_mcp.server.get_config", return_value=TEST_CONFIG):
            self.assertEqual(_page(1000, 4), (25, 4))

    def test_invalid_pagination_is_rejected(self) -> None:
        with patch("flexicontent_mcp.server.get_config", return_value=TEST_CONFIG):
            with self.assertRaises(ValueError):
                _page(0, 0)
            with self.assertRaises(ValueError):
                _page(10, -1)


class SearchTests(unittest.TestCase):
    def test_query_mapping_and_compaction(self) -> None:
        client = Mock()
        client.list_items.return_value = {
            "data": [
                {
                    "id": "7",
                    "attributes": {
                        "id": 7,
                        "title": "Appartement",
                        "state": 1,
                        "type_name": "Estate",
                    },
                }
            ],
            "meta": {"pagination": {"total": 1}},
        }

        with (
            patch("flexicontent_mcp.server.get_config", return_value=TEST_CONFIG),
            patch("flexicontent_mcp.server.get_client", return_value=client),
        ):
            result = flexi_search_items(
                query="appartement",
                type_id=3,
                field="field23",
                field_value="860000",
                field_match="like",
                limit=500,
            )

        params = client.list_items.call_args.args[0]
        self.assertIn(("filter[search]", "appartement"), params)
        self.assertIn(("filter[type]", 3), params)
        self.assertIn(("filter[field_value]", "860000"), params)
        self.assertIn(("filter[field_match]", "like"), params)
        self.assertIn(("page[limit]", 25), params)
        self.assertEqual(result["count"], 1)
        self.assertEqual(result["items"][0]["title"], "Appartement")


class WriteGuardTests(unittest.TestCase):
    def test_delete_requires_confirmation(self) -> None:
        with (
            patch("flexicontent_mcp.server.get_config", return_value=TEST_CONFIG),
            patch("flexicontent_mcp.server.get_client") as get_client,
        ):
            with self.assertRaises(ValueError):
                flexi_delete_item(id=7, confirm=False)
            get_client.assert_not_called()


class TaxonomyWriteTests(unittest.TestCase):
    def _entry(self, record_id: int, name: str) -> dict[str, object]:
        return {
            "id": str(record_id),
            "attributes": {"id": record_id, "name": name, "published": 1},
        }

    def test_describe_exposes_taxonomy_schemas(self) -> None:
        with patch("flexicontent_mcp.server.get_client") as get_client:
            result = flexi_describe(kind="taxonomies")

        get_client.assert_not_called()
        self.assertEqual(result["taxonomies"], TAXONOMY_SCHEMAS)
        self.assertIn("name", result["taxonomies"]["types"]["required"])

    def test_create_requires_resource_specific_field(self) -> None:
        with (
            patch("flexicontent_mcp.server.get_config", return_value=TEST_CONFIG),
            patch("flexicontent_mcp.server.get_client") as get_client,
        ):
            with self.assertRaises(ValueError):
                flexi_create_taxonomy("types", {"alias": "sans-nom"})
            get_client.assert_not_called()

    def test_create_posts_attributes_and_compacts_response(self) -> None:
        client = Mock()
        client.request.return_value = {"data": self._entry(12, "Test type")}

        with (
            patch("flexicontent_mcp.server.get_config", return_value=TEST_CONFIG),
            patch("flexicontent_mcp.server.get_client", return_value=client),
        ):
            result = flexi_create_taxonomy(
                "types",
                {"name": "Test type", "alias": None, "published": 1},
            )

        client.request.assert_called_once_with(
            "POST",
            "/types",
            payload={"name": "Test type", "published": 1},
        )
        self.assertEqual(result["created"]["name"], "Test type")

    def test_update_sends_only_changed_attributes(self) -> None:
        client = Mock()
        client.get_resource.return_value = {"data": self._entry(8, "Before")}
        client.request.return_value = {"data": self._entry(8, "After")}

        with (
            patch("flexicontent_mcp.server.get_config", return_value=TEST_CONFIG),
            patch("flexicontent_mcp.server.get_client", return_value=client),
        ):
            result = flexi_update_taxonomy("tags", 8, {"name": "After"})

        client.request.assert_called_once_with("PATCH", "/tags/8", payload={"name": "After"})
        self.assertEqual(result["before"]["name"], "Before")
        self.assertEqual(result["after"]["name"], "After")

    def test_delete_requires_confirmation(self) -> None:
        with (
            patch("flexicontent_mcp.server.get_config", return_value=TEST_CONFIG),
            patch("flexicontent_mcp.server.get_client") as get_client,
        ):
            with self.assertRaises(ValueError):
                flexi_delete_taxonomy("tags", 8, confirm=False)
            get_client.assert_not_called()

    def test_writes_are_disabled_in_read_only_mode(self) -> None:
        read_only = Config(
            base_url=TEST_CONFIG.base_url,
            token=TEST_CONFIG.token,
            read_only=True,
            verify_ssl=True,
            timeout=5.0,
            max_limit=25,
        )

        with (
            patch("flexicontent_mcp.server.get_config", return_value=read_only),
            patch("flexicontent_mcp.server.get_client") as get_client,
        ):
            with self.assertRaises(ValueError):
                flexi_create_taxonomy("tags", {"name": "Interdit"})
            with self.assertRaises(ValueError):
                flexi_update_taxonomy("tags", 8, {"name": "Interdit"})
            with self.assertRaises(ValueError):
                flexi_delete_taxonomy("tags", 8, confirm=True)
            get_client.assert_not_called()


class ItemWriteTests(unittest.TestCase):
    def _entry(self, item_id: int, catid: int) -> dict[str, object]:
        return {
            "id": str(item_id),
            "attributes": {"id": item_id, "title": "Item", "catid": catid},
        }

    def test_update_item_can_change_main_category(self) -> None:
        client = Mock()
        client.get_item.return_value = {"data": self._entry(151, 24)}
        client.request.return_value = {"data": self._entry(151, 27)}

        with (
            patch("flexicontent_mcp.server.get_config", return_value=TEST_CONFIG),
            patch("flexicontent_mcp.server.get_client", return_value=client),
        ):
            result = flexi_update_item(151, catid=27)

        client.request.assert_called_once_with(
            "PATCH", "/items/151", payload={"catid": 27}
        )
        self.assertEqual(result["before"]["catid"], 24)
        self.assertEqual(result["after"]["catid"], 27)


class UploadTests(unittest.TestCase):
    def _response(self) -> dict[str, object]:
        return {
            "data": {
                "id": "42",
                "attributes": {
                    "id": 42,
                    "filename": "photo.png",
                    "field_type": "image",
                    "field_value": [{"originalname": "photo.png"}],
                    "url": "https://example.test/uploads/photo.png",
                },
            }
        }

    def test_upload_accepts_base64_content(self) -> None:
        client = Mock()
        client.request.return_value = self._response()

        with (
            patch("flexicontent_mcp.server.get_config", return_value=TEST_CONFIG),
            patch("flexicontent_mcp.server.get_client", return_value=client),
        ):
            result = flexi_upload_file(
                filename="photo.png",
                content_base64=base64.b64encode(b"png").decode(),
                field_id=135,
                item_id=151,
            )

        client.request.assert_called_once_with(
            "POST",
            "/media",
            payload={
                "filename": "photo.png",
                "content_base64": base64.b64encode(b"png").decode(),
                "field_id": 135,
                "item_id": 151,
            },
        )
        self.assertEqual(result["uploaded"]["id"], 42)
        self.assertEqual(result["field_value"], [{"originalname": "photo.png"}])

    def test_upload_can_read_a_local_file(self) -> None:
        client = Mock()
        client.request.return_value = self._response()
        client.list_resource.return_value = {
            "data": [{"attributes": {"id": 135, "name": "image_principale"}}]
        }

        with tempfile.TemporaryDirectory() as tmp:
            source = Path(tmp) / "local photo.png"
            source.write_bytes(b"png")

            with (
                patch("flexicontent_mcp.server.get_config", return_value=TEST_CONFIG),
                patch("flexicontent_mcp.server.get_client", return_value=client),
            ):
                result = flexi_upload_file(content_path=str(source), field_name="image_principale")

        self.assertEqual(result["uploaded"]["filename"], "photo.png")

    def test_upload_requires_exactly_one_content_source(self) -> None:
        with patch("flexicontent_mcp.server.get_config", return_value=TEST_CONFIG):
            with self.assertRaises(ValueError):
                flexi_upload_file(filename="photo.png")
            with self.assertRaises(ValueError):
                flexi_upload_file(filename="photo.png", content_base64="eA==", content_path="/tmp/x")

    def test_upload_is_disabled_in_read_only_mode(self) -> None:
        read_only = Config(
            base_url=TEST_CONFIG.base_url,
            token=TEST_CONFIG.token,
            read_only=True,
            verify_ssl=True,
            timeout=5.0,
            max_limit=25,
        )

        with (
            patch("flexicontent_mcp.server.get_config", return_value=read_only),
            patch("flexicontent_mcp.server.get_client") as get_client,
        ):
            with self.assertRaises(ValueError):
                flexi_upload_file(filename="photo.png", content_base64="eA==")
            get_client.assert_not_called()


class ErrorTests(unittest.TestCase):
    def test_jsonapi_error_messages_are_extracted(self) -> None:
        payload = {"errors": [{"title": "Forbidden", "detail": "Not allowed"}]}
        self.assertEqual(_message_from_body("{}", 403, payload), "Not allowed")

    def test_http_error_becomes_api_error(self) -> None:
        from urllib.error import HTTPError

        body = b'{"errors":[{"detail":"Invalid payload"}]}'
        error = HTTPError("https://example.test", 422, "Unprocessable", {}, None)
        error.read = lambda: body  # type: ignore[method-assign]

        client = FlexiClient(TEST_CONFIG)
        with patch("flexicontent_mcp.api.urlopen", side_effect=error):
            with self.assertRaises(FlexiApiError) as ctx:
                client.request("POST", "/items", payload={})

        self.assertEqual(ctx.exception.status, 422)
        self.assertEqual(ctx.exception.message, "Invalid payload")


if __name__ == "__main__":
    unittest.main()
