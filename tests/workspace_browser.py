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


def check_widths(page):
    for width in [390, 1366]:
        page.set_viewport_size({"width": width, "height": 844})
        page.wait_for_function(
            "document.documentElement.scrollWidth <= window.innerWidth + 1", timeout=5_000
        )


def check_admin(page, visit):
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


def check_dashboard(page, visit):
    visit("/dashboard.php?calendar_date=2026-03-26")
    expect(page.locator("#calendarLoadStatus")).to_be_hidden()
    calendar = page.locator("#calendar")
    expect(calendar).to_be_visible()
    expect(calendar).to_contain_text("23.03.2026")
    expect(calendar).to_contain_text("29.03.2026")
    check_widths(page)
    print("PASS local calendar, German week and DST boundary", flush=True)


def check_charts(page, visit):
    visit("/supervisor.php")
    page.locator("#team-statistics > summary").click()
    toggle = page.locator("#team-diagrams > summary")
    toggle.click()
    charts = page.locator("#team-diagrams canvas")
    expect(charts).to_have_count(2)
    for i in range(2):
        expect(charts.nth(i)).to_be_visible()
    page.wait_for_function(
        """() => [...document.querySelectorAll('#team-diagrams canvas')].every(canvas => {
            const chart = window.Chart?.getChart(canvas);
            return chart?.config.type === 'bar' && chart.width > 0 && chart.height > 0
                && chart.data.labels.length === chart.data.datasets[0].data.length;
        })"""
    )
    check_widths(page)
    toggle.click()
    expect(charts.first).to_be_hidden()
    toggle.click()
    expect(charts.first).to_be_visible()
    print("PASS both local team charts, resizing and reopening", flush=True)


def run():
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(headless=True, executable_path=which("chromium"))
        page = browser.new_page(
            viewport={"width": 1440, "height": 940}, locale="de-DE", timezone_id="Europe/Berlin"
        )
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
        check_admin(page, visit)
        check_dashboard(page, visit)
        check_charts(page, visit)
        for area in ["index", "history", "vacation", "settings"]:
            visit(f"/{area}.php")
            check_widths(page)
        print("PASS home, history, leave and settings at both widths", flush=True)
        assert not errors, errors[:3]
        browser.close()


if __name__ == "__main__":
    run()
