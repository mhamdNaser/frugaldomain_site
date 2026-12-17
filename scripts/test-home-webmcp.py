"""Run with a local PHP server on port 8872."""
import json
import os
import re
from pathlib import Path
from urllib.parse import urlparse
from playwright.sync_api import sync_playwright

def check_organization(html):
    nodes = [json.loads(raw) for raw in re.findall(r'<script[^>]*type="application/ld\+json"[^>]*>(.*?)</script>', html, re.S)]
    org, = [node for node in nodes if node.get("@type") == "Organization"]
    assert org["telephone"] == "+963954522678"
    assert org["address"] == "Damascus, Syria"
    assert org["location"]["@type"] == "Place"
    assert org["location"]["address"] == {"@type": "PostalAddress", "addressLocality": "Damascus", "addressCountry": "SY"}


origin = "http://127.0.0.1:8872"
with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.getenv("CHROME_PATH"), headless=True, args=["--enable-experimental-web-platform-features"])
    for mode, lang in [("native", ""), ("late", ""), ("unsupported", "")] + [
        ("mock", lang) for lang in ("", "ar", "tr", "hi", "zh")
    ]:
        page = browser.new_page()
        errors = []
        page.on("pageerror", lambda e: errors.append(str(e)))
        page.on("console", lambda m: errors.append(m.text) if "registration failed" in m.text else None)
        if mode != "native":
            value = "{registerTool(t){ window.tools.push(t) }}" if mode == "mock" else "undefined"
            page.add_init_script("Object.defineProperty(document,'modelContext',{value:undefined});window.tools=[];Object.defineProperty(navigator,'modelContext',{configurable:true,value:"+value+"})")
        if mode == "late":
            page.add_init_script("""
                document.addEventListener('DOMContentLoaded', () => {
                    Object.defineProperty(navigator, 'modelContext', {
                        value: {registerTool(tool) { window.tools.push(tool) }}
                    });
                }, {once:true});
            """)
        # Mirror Apache's home rewrite while keeping the browser on the canonical path.
        url = origin + "/" + lang
        def serve(route):
            if route.request.url == url:
                route.fulfill(response=page.request.get(origin + "/home-preview.php?lang=" + lang))
            elif route.request.url.startswith(origin + "/"):
                asset = Path(urlparse(route.request.url).path.lstrip("/")).resolve()
                if asset.is_relative_to(Path("assets").resolve()) and asset.is_file():
                    route.fulfill(path=asset)
                else:
                    route.abort()
            else:
                route.abort()
        page.route("**/*", serve)
        response = page.goto(url, wait_until="networkidle")
        assert response.status == 200
        check_organization(response.text())
        check_organization(page.content())
        print(mode, lang, page.evaluate("typeof (document.modelContext ?? navigator.modelContext)?.registerTool"), errors, flush=True)
        assert not errors and page.locator("main").count()
        assert page.locator("form[toolname=search_frugal_catalog][tooldescription]").count() == 1
        if mode in ("mock", "late"):
            assert page.evaluate("window.tools.length") == 1
            def search(query):
                return page.evaluate("async query => JSON.parse((await window.tools[0].execute({query})).content[0].text)", query)
            rows = search("")
            assert len(rows) == 24 and search("JSON") and search("ضغط") and not search("no_such_tool")
            for row in rows:
                assert row["url"].startswith(url.rstrip("/") + "/")
                assert (Path(urlparse(row["url"]).path.lstrip("/")) / "index.html").exists()
        page.close()
    browser.close()
