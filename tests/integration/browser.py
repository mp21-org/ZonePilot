"""Browser and HTTP security regression tests against the isolated CI app."""
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import sync_playwright, expect

BASE = "https://localhost:18443"
PASSWORD = "CI-only-password-123!"
BOOTSTRAP = "/assets/vendor/bootstrap/5.3.9"
ICONS = "/assets/vendor/bootstrap-icons/1.13.2"
BOOTSTRAP_SCRIPT = BOOTSTRAP + "/js/bootstrap.bundle.min.js"
SCREENSHOTS = Path(__file__).resolve().parent / "screenshots"


def check_local_assets(browser):
    context = browser.new_context(ignore_https_errors=True, service_workers="block")
    page = context.new_page()
    blocked = []
    successful = set()
    origin = urlsplit(BASE)

    def local_only(route):
        url = urlsplit(route.request.url)
        if (url.scheme, url.netloc) != (origin.scheme, origin.netloc):
            blocked.append(route.request.url)
            route.abort()
        else:
            route.continue_()

    def record_response(response):
        if response.ok:
            successful.add(urlsplit(response.url).path)

    context.route("**/*", local_only)
    page.on("response", record_response)
    try:
        response = page.goto(BASE)
        assert response and response.ok
        expect(page.get_by_role("button", name="Anmelden")).to_be_visible()
        assert page.evaluate("window.bootstrap?.Alert.VERSION") == "5.3.9"
        assert page.evaluate("getComputedStyle(document.documentElement).getPropertyValue('--bs-blue').trim()") == "#0d6efd"
        icon = page.locator(".brand .bi-diamond")
        expect(icon).to_be_visible()
        assert icon.evaluate("(element) => getComputedStyle(element, '::before').fontFamily") == "bootstrap-icons"
        assert page.evaluate("async () => (await document.fonts.load('16px bootstrap-icons')).length") > 0
        assert icon.evaluate("(element) => getComputedStyle(element, '::before').content") not in ("none", "normal", '""')
        expected = {
            BOOTSTRAP + "/css/bootstrap.min.css",
            BOOTSTRAP_SCRIPT,
            ICONS + "/bootstrap-icons.min.css",
            ICONS + "/fonts/bootstrap-icons.woff2",
            "/style.css",
        }
        assert expected <= successful, f"Assets not loaded: {expected - successful}"
        assert not blocked, f"Unexpected external requests: {blocked}"
        assert page.locator("script").count() == 1
        assert page.locator("script").get_attribute("src") == BOOTSTRAP_SCRIPT
    finally:
        context.close()
    print("PASS: Bootstrap CSS, JS and icon font load with external network requests blocked")


def login(page, email):
    response = page.goto(BASE)
    assert response and response.ok
    headers = response.headers
    assert headers["x-frame-options"] == "DENY"
    assert headers["x-content-type-options"] == "nosniff"
    assert "frame-ancestors 'none'" in headers["content-security-policy"]
    assert headers["cache-control"] == "no-store"
    page.get_by_label("E-Mail").fill(email)
    page.get_by_label("Passwort").fill(PASSWORD)
    page.get_by_role("button", name="Anmelden").click()
    expect(page.get_by_role("heading", name="Zonenübersicht")).to_be_visible()
    cookies = [c for c in page.context.cookies() if c["name"] == "PHPSESSID"]
    assert len(cookies) == 1
    assert cookies[0]["secure"] and cookies[0]["httpOnly"]
    assert cookies[0]["sameSite"] == "Strict"


def check_layout_and_screenshots(browser):
    """Only capture the disposable integration stack and its synthetic fixtures."""
    SCREENSHOTS.mkdir(exist_ok=True)
    desktop = browser.new_context(ignore_https_errors=True, viewport={"width": 1440, "height": 1000},
                                  device_scale_factor=1, reduced_motion="reduce")
    try:
        page = desktop.new_page()
        login(page, "admin@example.test")
        nav = page.get_by_role("navigation", name="Hauptnavigation")
        expect(nav).to_be_visible()
        expect(nav.get_by_role("link", name="DNS-Zonen")).to_be_visible()
        expect(page.get_by_role("link", name="other.example.test.")).to_be_visible()
        expect(page.get_by_role("button", name="Menü")).not_to_be_visible()
        expect(page.get_by_label("Eigentümer-ID")).to_be_visible()
        assert page.evaluate("document.documentElement.scrollWidth <= window.innerWidth")
        page.evaluate("document.fonts.ready")
        page.screenshot(path=SCREENSHOTS / "zones-desktop.png", full_page=True, animations="disabled")
        # Keyboard skip link must become visible and focus the content landmark.
        page.keyboard.press("Tab")
        expect(page.get_by_role("link", name="Zum Inhalt springen")).to_be_focused()
        page.keyboard.press("Enter")
        expect(page.locator("#main-content")).to_be_focused()
    finally:
        desktop.close()

    mobile = browser.new_context(ignore_https_errors=True,
                                 viewport={"width": 390, "height": 844}, device_scale_factor=1,
                                 is_mobile=True, has_touch=True, reduced_motion="reduce")
    try:
        page = mobile.new_page()
        login(page, "customer@example.test")
        expect(page.get_by_role("link", name="pull.example.test.")).to_be_visible()
        expect(page.get_by_role("link", name="other.example.test.")).to_have_count(0)
        expect(page.get_by_label("Eigentümer-ID")).to_have_count(0)
        menu = page.get_by_role("button", name="Menü")
        nav = page.get_by_role("navigation", name="Hauptnavigation")
        expect(menu).to_be_visible()
        expect(nav).not_to_be_visible()
        assert page.evaluate("document.documentElement.scrollWidth <= window.innerWidth")
        page.evaluate("document.fonts.ready")
        page.screenshot(path=SCREENSHOTS / "zones-mobile.png", full_page=True, animations="disabled")
        menu.click()
        expect(menu).to_have_attribute("aria-expanded", "true")
        expect(nav).to_be_visible()
        expect(nav.get_by_role("link", name="DNS-Zonen")).to_be_visible()
        expect(page.get_by_role("button", name="Abmelden")).to_be_visible()
        page.screenshot(path=SCREENSHOTS / "navigation-mobile.png", full_page=True, animations="disabled")
        menu.click()
        expect(menu).to_have_attribute("aria-expanded", "false")
        expect(nav).not_to_be_visible()
        page.get_by_role("link", name="pull.example.test.").click()
        expect(page.get_by_role("heading", name="DNS-Einträge")).to_be_visible()
        expect(page.get_by_role("button", name="DNSSEC aktivieren")).to_have_count(0)
        assert page.evaluate("document.documentElement.scrollWidth <= window.innerWidth")
    finally:
        mobile.close()
    print("PASS: responsive desktop/mobile layout, keyboard access, mobile navigation and screenshots")


def run(browser):
    check_local_assets(browser)
    check_layout_and_screenshots(browser)
    # The self-signed certificate is generated for this disposable stack only.
    customer = browser.new_context(ignore_https_errors=True)
    page = customer.new_page()
    login(page, "customer@example.test")
    expect(page.get_by_role("link", name="pull.example.test.")).to_be_visible()
    expect(page.get_by_role("link", name="other.example.test.")).to_have_count(0)
    csrf = page.locator('input[name="csrf"]').first.input_value()
    # Direct object reference: customers cannot read or mutate another tenant's zone.
    page.goto(BASE + "/?zone=other.example.test.")
    expect(page.get_by_text("Zone konnte nicht geladen werden.")).to_be_visible()
    assert "alert(1)" not in page.content()
    data = {"action": "replace", "zone": "other.example.test.", "owner": "@",
            "type": "A", "ttl": "60", "records": "192.0.2.99", "csrf": csrf}
    response = page.request.post(BASE + "/", form=data)
    assert "Zone not available." in response.text()
    # CSRF checks run before a valid authenticated update.
    data["zone"] = "pull.example.test."
    data["csrf"] = "forged-token"
    response = page.request.post(BASE + "/", form=data)
    assert "Invalid CSRF token." in response.text()
    response = page.request.get(BASE + "/?zone=pull.example.test.")
    assert "192.0.2.99" not in response.text()
    # Normal form interaction must actually save the record.
    page.goto(BASE + "/?zone=pull.example.test.")
    page.get_by_label("Name (@ oder relativ)").fill("@")
    page.locator('select[name="type"]').select_option("A")
    page.locator('input[name="ttl"]').fill("60")
    page.locator('textarea[name="records"]').fill("192.0.2.99")
    page.get_by_role("button", name="RRset speichern / ersetzen").click()
    expect(page.get_by_text("192.0.2.99", exact=True)).to_be_visible()
    expect(page.get_by_text("192.0.2.10", exact=True)).to_have_count(0)
    page.get_by_role("button", name="Abmelden").click()
    expect(page.get_by_role("button", name="Anmelden")).to_be_visible()
    page.goto(BASE + "/?zone=pull.example.test.")
    expect(page.get_by_role("button", name="Anmelden")).to_be_visible()
    customer.close()
    print("PASS: login, cookie flags, tenant isolation, CSRF, RRset edit, logout")

    admin = browser.new_context(ignore_https_errors=True)
    page = admin.new_page()
    login(page, "admin@example.test")
    page.goto(BASE + "/?zone=other.example.test.")
    expect(page.get_by_text("alert(1)", exact=False)).to_be_visible()
    assert page.locator("script").count() == 1
    assert page.locator("script").get_attribute("src") == BOOTSTRAP_SCRIPT
    assert "&lt;script&gt;" in page.content()
    admin.close()
    print("PASS: stored DNS text is escaped in the browser")

    anonymous = browser.new_context(ignore_https_errors=True)
    page = anonymous.new_page()
    page.goto(BASE)
    for _ in range(10):
        page.get_by_label("E-Mail").fill("unknown@example.test")
        page.get_by_label("Passwort").fill("incorrect")
        page.get_by_role("button", name="Anmelden").click()
        expect(page.get_by_text("Anmeldung fehlgeschlagen.")).to_be_visible()
    page.get_by_label("E-Mail").fill("admin@example.test")
    page.get_by_label("Passwort").fill(PASSWORD)
    page.get_by_role("button", name="Anmelden").click()
    expect(page.get_by_text("Zu viele Anmeldeversuche.", exact=False)).to_be_visible()
    anonymous.close()
    print("PASS: login rate limit blocks repeated failures")


with sync_playwright() as playwright:
    browser = playwright.chromium.launch()
    try:
        run(browser)
    finally:
        browser.close()
