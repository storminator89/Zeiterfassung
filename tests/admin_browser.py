"""Read-only Chromium checks for the disposable instance from local_http_journey.py."""
from shutil import which

from playwright.sync_api import expect, sync_playwright


BASE = "http://127.0.0.1:18081"


def check_selection(page, key):
    panes = page.locator("[data-admin-pane]:visible")
    expect(panes).to_have_count(1)
    expect(panes).to_have_attribute("data-admin-pane", key)
    expect(page.locator(".chrono-admin-tabs [aria-current=page]")).to_have_attribute(
        "href", f"admin.php?section={key}"
    )


def run():
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True, executable_path=which("chromium"))
        page = browser.new_page(viewport={"width": 1440, "height": 940})
        page.set_default_timeout(30_000)
        page.set_default_navigation_timeout(60_000)
        errors = []
        page.on("response", lambda r: errors.append(f"{r.status} {r.url.split('?')[0]}") if r.status >= 400 else None)
        page.on("pageerror", lambda error: errors.append(str(error)))
        page.on("console", lambda message: errors.append(message.text) if message.type == "error" else None)

        def visit(path):
            response = page.goto(BASE + path)
            assert response.status == 200 and page.url.startswith(BASE + "/"), path

        visit("/login.php")
        page.fill("#login-username", "disposable-smoke-admin")
        page.fill("#login-password", "Disposable-Fixture-Only-82!")
        page.click("form[action='login.php'] [type=submit]")
        page.wait_for_url(lambda url: "login.php" not in url)
        visit("/admin.php?section=rules")
        check_selection(page, "rules")

        # Add and remove an unsaved row. A template must never submit extra fields.
        rows = page.locator("#pauseSettingsTable tbody tr")
        initial = rows.count()
        page.click("#addRow")
        expect(rows).to_have_count(initial + 1)
        expect(rows.last.locator("input").first).to_be_focused()
        expect(rows.last.locator("input").last).to_have_value("")
        rows.last.locator(".remove-row").click()
        expect(rows).to_have_count(initial)
        print("PASS pause rule template, focus and removal", flush=True)

        page.evaluate("location.hash = 'user-management'")
        check_selection(page, "users")
        page.locator("[data-read-user]").first.click()
        expect(page.locator("#editUserModal")).to_be_visible(timeout=30_000)
        expect(page.locator("#edit_username")).to_have_value("disposable-smoke-admin")
        page.click("[data-local-close-user]")
        expect(page.locator("#editUserModal")).to_be_hidden()
        expect(page.locator("#edit_user_id")).to_have_value("")
        print("PASS user details and modal cleanup", flush=True)

        page.set_viewport_size({"width": 390, "height": 844})
        for anchor, pane in [("department-management", "departments"), ("pause-settings", "rules")]:
            page.evaluate("hash => { location.hash = hash; }", anchor)
            check_selection(page, pane)
            assert page.evaluate("document.documentElement.scrollWidth <= window.innerWidth + 1"), pane
        page.evaluate("location.hash = 'unknown-panel'")
        check_selection(page, "rules")
        print("PASS mobile layout, deep links and unknown anchors", flush=True)
        assert not errors, errors[:3]
        browser.close()


if __name__ == "__main__":
    run()
