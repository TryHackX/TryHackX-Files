import time

import pytest
import upload_server as us

PAGE = {"sec-fetch-mode": "navigate", "accept": "text/html"}


@pytest.mark.usefixtures("server_database")
class TestRefusedDownloads:
    def busy(self, real_site, resource="other"):
        real_site.insert("active_downloads", ip_address=real_site.ADDRESS, file_id=resource,
                         started_at=int(time.time()), instance_id="t", heartbeat_at=int(time.time()))

    def guest(self, real_site, **limits):
        for name, value in limits.items():
            real_site.sql(f"UPDATE fh_groups SET {name}=%s WHERE slug='guest'", value)

    def test_a_person_returns_to_the_page_of_the_file_and_a_program_gets_the_answer(self, real_site):
        self.guest(real_site, concurrent_downloads=1)
        self.busy(real_site)
        file_id = real_site.file()

        async def scenario():
            person = await real_site.download(file_id, headers=PAGE)
            old_browser = await real_site.download(file_id, headers={"accept": "text/html,*/*;q=0.8"})
            program = await real_site.download(file_id)
            script = await real_site.download(file_id, headers={"sec-fetch-mode": "cors", "accept": "text/html"})
            return person, old_browser, program, script

        person, old_browser, program, script = real_site.run(scenario)

        assert (person.status, person.headers["location"]) == (303, f"../f/{file_id}?refused=parallel")
        assert person.headers["cache-control"] == "no-store"
        assert old_browser.status == 303
        assert (program.status, program.json()) == (429, {"detail": "Too many concurrent downloads."})
        assert script.status == 429

    def test_every_reason_has_its_code(self, real_site):
        file_id = real_site.file(b"x" * 100)
        gone = real_site.file(expires_at=1)
        capped = real_site.file(max_downloads=1, downloads=1)

        async def refused(resource, **limits):
            self.guest(real_site, concurrent_downloads=0, concurrent_connections_per_file=0, transfer_quota_bytes=0)
            self.guest(real_site, **limits)
            us.settings_cache["checked_at"] = 0
            return (await real_site.download(resource, headers=PAGE)).headers["location"]

        async def scenario():
            self.busy(real_site, file_id)
            return [
                await refused(file_id, concurrent_connections_per_file=1),
                await refused(file_id, transfer_quota_bytes=10),
                await refused(gone),
                await refused(capped),
            ]

        assert real_site.run(scenario) == [
            f"../f/{file_id}?refused=same_file",
            f"../f/{file_id}?refused=transfer",
            f"../f/{gone}",
            f"../f/{capped}?refused=limit",
        ]

    def test_a_used_token_still_finds_its_page_but_only_for_the_same_visitor(self, real_site):
        file_id = real_site.file()

        async def scenario():
            token = real_site.download_token(file_id)
            assert (await real_site.download(file_id, token=token, headers=PAGE)).status == 200
            real_site.sql("UPDATE fh_files SET max_downloads=9")
            resumed = await real_site.download(file_id, token=token, headers={**PAGE, "range": "bytes=0-"})
            assert resumed.status == 403, "a download that goes on never becomes a page"
            return [
                (await real_site.download(file_id, token=token, headers=PAGE, **options)).headers["location"]
                for options in ({}, {"address": "198.51.100.77"})
            ] + [
                (await real_site.download(file_id, token=token, headers=PAGE)).headers["location"]
                for token in ("a" * 64, "https://evil.example/")
            ]

        assert real_site.run(scenario) == [
            f"../f/{file_id}?refused=stale", "../?msg=dl_stale", "../?msg=dl_stale", "../?msg=dl_stale",
        ]

    def test_a_collection_returns_to_its_own_page(self, real_site):
        self.guest(real_site, concurrent_downloads=1)
        self.busy(real_site)
        file_id = real_site.file()
        real_site.insert("collections", id="coll1", name="All", delete_token="x", created_at=int(time.time()))
        real_site.insert("collection_files", collection_id="coll1", file_id=file_id, position=0)

        async def scenario():
            token = real_site.download_token("coll1")
            answers = [await real_site.call("GET", f"/collection?id={name}&dt={token}", PAGE) for name in ("//evil.example", "coll1")]
            real_site.sql("UPDATE fh_collections SET password_hash='x'")
            answers.append(await real_site.call("GET", f"/collection?id=coll1&dt={token}", PAGE))
            return [answer.headers["location"] for answer in answers]

        strange, own, locked = real_site.run(scenario)

        assert strange.startswith("../c/coll1")
        assert own == "../c/coll1?refused=parallel"
        assert locked == "../c/coll1?refused=locked"

    def test_a_server_without_its_database_sends_people_to_the_home_page(self, real_site, monkeypatch):
        async def gone():
            raise us.HTTPException(status_code=503, detail="Database unavailable")

        monkeypatch.setattr(us, "require_storage_ready", gone)

        answer = real_site.run(lambda: real_site.download("x", token="b" * 64, headers=PAGE))

        assert (answer.status, answer.headers["location"]) == (303, "../?msg=dl_busy")

    def test_other_addresses_keep_their_plain_answers(self, real_site):
        answer = real_site.run(lambda: real_site.call("GET", "/thumb?id=../x", PAGE))

        assert answer.status in (400, 404) and "detail" in answer.json()


def test_a_site_without_short_links_sends_people_to_the_long_ones(monkeypatch):
    assert us.share_path("download.php", "abc") == "/f/abc"
    monkeypatch.setitem(us.settings_cache, "short_links", False)
    assert (us.share_path("download.php", "abc"), us.share_path("collection.php", "abc")) == ("/download.php?id=abc", "/collection.php?id=abc")
