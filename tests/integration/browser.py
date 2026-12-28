"""Browser and HTTP security regression tests against the isolated CI app."""
from playwright.sync_api import sync_playwright, expect

BASE = "https://localhost:18443"
PASSWORD = "CI-only-password-123!"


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


def run(browser):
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
    page.get_by_label("Typ", exact=True).select_option("A")
    page.get_by_label("TTL").fill("60")
    page.get_by_label("Werte (ein vollständiger DNS-Wert pro Zeile)").fill("192.0.2.99")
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
    assert page.locator("script").count() == 0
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
