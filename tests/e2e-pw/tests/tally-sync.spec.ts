import { expect, test } from "@playwright/test";
import {
    assertNoHorizontalOverflow,
    attachStrictErrorCollectors,
    getCsrfToken,
    loadE2EState,
    loginAdmin,
    saveNamedScreenshot,
    visitAndVerifyPage,
    waitForChartMounted,
} from "../helpers/tally";

const state = loadE2EState();
const base = `${state.adminUrlPrefix}/tally-sync`;

const EXPECTED_VOUCHER_TYPES = [
    "sales",
    "quotation",
    "sales_order",
    "delivery_note",
    "credit_note",
    "receipt",
    "purchase",
    "purchase_order",
    "receipt_note",
    "debit_note",
    "payment",
    "contra",
    "journal",
    "stock_journal",
];

test.describe.serial("Tally Live Sync Admin E2E Verification", () => {
    test("Super Admin verifies all 7 hubs, Chart.js, 3-locale switcher, pairing deep link, 14-voucher Dr/Cr preview, reports, stock, parties/ageing, backups & team access", async ({
        page,
    }, testInfo) => {
        const vp = testInfo.project.name;
        const collector = attachStrictErrorCollectors(page);

        await loginAdmin(
            page,
            state.adminUrlPrefix,
            state.superAdmin.email,
            state.superAdmin.password,
        );

        // 1. Hub 1: Tally Pulse 360° Dashboard (EN)
        await visitAndVerifyPage(page, base, collector, `${vp}:Dashboard EN`);
        await expect(page.locator("h1")).toContainText("Tally Live Overview");
        await expect(page.locator("html")).toHaveAttribute("lang", "en");
        await expect(page.getByText("Live Sync Active")).toBeVisible();
        await expect(page.getByText(state.partyLedgerName).first()).toBeVisible();
        await waitForChartMounted(page, "tally-pulse-sales-collections");
        await assertNoHorizontalOverflow(page, `${vp}:Dashboard EN post-chart`);
        collector.assertClean(`${vp}:Dashboard EN`);
        await saveNamedScreenshot(page, `${vp}-dashboard-en.png`);

        // 2. 3-Locale Switcher: EN -> Hinglish -> Hindi -> EN
        const switcher = page.locator('[aria-label="Language Switcher"]');
        await expect(switcher).toBeVisible();

        await Promise.all([
            page.waitForNavigation({ waitUntil: "networkidle" }),
            switcher.getByRole("button", { name: "Hinglish" }).click(),
        ]);

        await expect(page.locator("h1")).toContainText("Tally Live Hisab-Kitab");
        await expect(page.getByText("Bakaya Lena (Receivables)")).toBeVisible();
        await expect(page.locator("html")).toHaveAttribute("lang", "en");
        await waitForChartMounted(page, "tally-pulse-sales-collections");
        await assertNoHorizontalOverflow(page, `${vp}:Dashboard Hinglish`);
        collector.assertClean(`${vp}:Dashboard Hinglish`);
        await saveNamedScreenshot(page, `${vp}-dashboard-hinglish.png`);

        await Promise.all([
            page.waitForNavigation({ waitUntil: "networkidle" }),
            switcher.getByRole("button", { name: "हिन्दी" }).click(),
        ]);

        await expect(page.locator("h1")).toContainText("टैली लाइव हिसाब-किताब");
        await expect(page.locator("html")).toHaveAttribute("lang", "hi_IN");
        await waitForChartMounted(page, "tally-pulse-sales-collections");
        await assertNoHorizontalOverflow(page, `${vp}:Dashboard Hindi`);
        collector.assertClean(`${vp}:Dashboard Hindi`);

        await Promise.all([
            page.waitForNavigation({ waitUntil: "networkidle" }),
            switcher.getByRole("button", { name: "EN" }).click(),
        ]);

        await expect(page.locator("h1")).toContainText("Tally Live Overview");
        await expect(page.locator("html")).toHaveAttribute("lang", "en");

        // 3. Hub 2: 1-Click Pairing & Connector Console
        await visitAndVerifyPage(
            page,
            `${base}/setup`,
            collector,
            `${vp}:Setup Console`,
        );

        await expect(
            page.locator(`form[action*="/rotate-token"]`),
        ).toBeVisible();
        await expect(page.locator(`form[action*="/revoke"]`)).toBeVisible();
        await expect(page.locator(`form[action*="/purge"]`)).toBeVisible();

        await page.fill('input[name="agent_label"]', `PW ${vp} Counter PC`);
        await Promise.all([
            page.waitForNavigation({ waitUntil: "networkidle" }),
            page
                .locator('form[action*="/pair-code"] button[type="submit"]')
                .click(),
        ]);

        const pairCodeText = await page
            .locator("span.tracking-widest")
            .first()
            .innerText();
        expect(pairCodeText.trim()).toMatch(/^[A-Z0-9]{4}-[A-Z0-9]{4}$/);

        const deepLinkHref = await page
            .locator('a[href^="http://127.0.0.1:19450/pair?server="]')
            .first()
            .getAttribute("href");
        expect(deepLinkHref).toBeTruthy();
        expect(deepLinkHref).toContain(
            `&code=${encodeURIComponent(pairCodeText.trim())}`,
        );

        await assertNoHorizontalOverflow(page, `${vp}:Setup Post-Pair`);
        collector.assertClean(`${vp}:Setup Post-Pair`);

        // 4. Hub 3: Billing & Voucher Studio + 14-Voucher Composer + Dr/Cr Preview
        await visitAndVerifyPage(
            page,
            `${base}/vouchers`,
            collector,
            `${vp}:Vouchers Register`,
        );
        await expect(page.getByText(state.voucherNumber).first()).toBeVisible({
            timeout: 15000,
        });
        await assertNoHorizontalOverflow(page, `${vp}:Vouchers DataGrid`);

        await visitAndVerifyPage(
            page,
            `${base}/vouchers/create/compose`,
            collector,
            `${vp}:Voucher Composer`,
        );

        const entitySelect = page.locator("select").first();
        const optionValues = await entitySelect
            .locator("option")
            .evaluateAll((opts) =>
                opts.map((opt) => (opt as HTMLOptionElement).value),
            );

        for (const voucherType of EXPECTED_VOUCHER_TYPES) {
            expect(
                optionValues,
                `Missing voucher type ${voucherType} in composer`,
            ).toContain(voucherType);
        }

        expect(optionValues).toContain("ledger");
        expect(optionValues).toContain("stock_item");

        // Select Party Ledger & build a balanced 4-leg intra-state GST Sales voucher
        const partySelect = page
            .locator("label", { hasText: "Party Ledger (Synced)" })
            .locator("..")
            .locator("select");
        await partySelect.selectOption(state.partyLedgerGuid);

        const addLegBtn = page.getByRole("button", { name: "+ Add Ledger Leg" });
        await addLegBtn.click();
        await addLegBtn.click();

        const ledgerRows = page.locator(
            'div.grid.grid-cols-1.gap-2.rounded-lg.border',
        );
        await expect(ledgerRows).toHaveCount(4);

        // Row 0: Party Dr 11800
        await ledgerRows.nth(0).locator("select").nth(0).selectOption(state.partyLedgerGuid);
        await ledgerRows.nth(0).locator("select").nth(1).selectOption("dr");
        await ledgerRows.nth(0).locator('input[type="number"]').fill("11800");

        // Row 1: Sales Cr 10000
        await ledgerRows.nth(1).locator("select").nth(0).selectOption(state.salesLedgerGuid);
        await ledgerRows.nth(1).locator("select").nth(1).selectOption("cr");
        await ledgerRows.nth(1).locator('input[type="number"]').fill("10000");

        // Row 2: Output CGST Cr 900
        await ledgerRows.nth(2).locator("select").nth(0).selectOption(state.cgstLedgerGuid);
        await ledgerRows.nth(2).locator("select").nth(1).selectOption("cr");
        await ledgerRows.nth(2).locator('input[type="number"]').fill("900");

        // Row 3: Output SGST Cr 900
        await ledgerRows.nth(3).locator("select").nth(0).selectOption(state.sgstLedgerGuid);
        await ledgerRows.nth(3).locator("select").nth(1).selectOption("cr");
        await ledgerRows.nth(3).locator('input[type="number"]').fill("900");

        await page.getByRole("button", { name: /Preview Dr\/Cr/i }).click();

        await expect(page.getByText("YES (0 paise diff)")).toBeVisible({
            timeout: 15000,
        });
        await expect(page.getByText("DEBIT (Dr)")).toBeVisible();
        await expect(page.getByText("CREDIT (Cr)")).toBeVisible();
        await assertNoHorizontalOverflow(page, `${vp}:Voucher Composer Preview`);
        collector.assertClean(`${vp}:Voucher Composer Preview`);
        await saveNamedScreenshot(page, `${vp}-voucher-composer-preview.png`);

        // Verify Voucher Detail + Super Admin External Cancel button visible
        await visitAndVerifyPage(
            page,
            `${base}/vouchers/${state.voucherId}`,
            collector,
            `${vp}:Voucher Detail`,
        );
        await expect(
            page.locator(`form[action*="/cancel-external"]`),
        ).toBeVisible();

        // 5. Hub 4: Financial, Inventory & GST Reports Hub + switching P&L, BS, TB, GST
        await visitAndVerifyPage(
            page,
            `${base}/reports`,
            collector,
            `${vp}:Reports Hub`,
        );
        await saveNamedScreenshot(page, `${vp}-reports-hub.png`);

        for (const reportCheck of [
            { slug: "profit_and_loss", expectedText: "24500000" },
            { slug: "balance_sheet", expectedText: "98500000" },
            { slug: "trial_balance", expectedText: "Balanced" },
            { slug: "gst_summary", expectedText: "8301" },
        ]) {
            await visitAndVerifyPage(
                page,
                `${base}/reports/view/${reportCheck.slug}`,
                collector,
                `${vp}:Report ${reportCheck.slug}`,
            );
            await expect(
                page.getByText(reportCheck.expectedText).first(),
            ).toBeVisible();
        }

        // 6. Hub 5: Live Stock & Opt-In Catalog Bridge
        await visitAndVerifyPage(
            page,
            `${base}/stock`,
            collector,
            `${vp}:Stock Hub`,
        );
        await expect(page.getByText(state.stockItemName).first()).toBeVisible({
            timeout: 15000,
        });
        await assertNoHorizontalOverflow(page, `${vp}:Stock DataGrid`);

        for (const tab of ["groups", "godowns", "reorder"]) {
            await visitAndVerifyPage(
                page,
                `${base}/stock?tab=${tab}`,
                collector,
                `${vp}:Stock Tab ${tab}`,
            );
        }

        await visitAndVerifyPage(
            page,
            `${base}/stock/mapping`,
            collector,
            `${vp}:Stock SKU Mapping`,
        );
        const priceCheckbox = page.locator(
            'form[action*="/price-override"] input[type="checkbox"][name="auto_sync_price"]',
        );
        await expect(priceCheckbox).toBeVisible();
        await expect(priceCheckbox).not.toBeChecked();

        // 7. Hub 6: Parties 360°, Ageing & Auto Reminders
        await visitAndVerifyPage(
            page,
            `${base}/parties`,
            collector,
            `${vp}:Parties Hub`,
        );
        await expect(page.getByText(state.partyLedgerName).first()).toBeVisible({
            timeout: 15000,
        });

        await visitAndVerifyPage(
            page,
            `${base}/parties/${state.partyLedgerId}`,
            collector,
            `${vp}:Party 360`,
        );
        await waitForChartMounted(page, `tally-party-trend-${state.partyLedgerId}`);
        await assertNoHorizontalOverflow(page, `${vp}:Party 360 post-chart`);

        await visitAndVerifyPage(
            page,
            `${base}/receivables`,
            collector,
            `${vp}:Receivables Ageing`,
        );
        await expect(page.getByText("Not Due").first()).toBeVisible();
        await expect(page.getByText("0-30d").first()).toBeVisible();
        await expect(page.getByText("31-60d").first()).toBeVisible();
        await expect(
            page.getByText("120+d", { exact: true }).first(),
        ).toBeVisible();
        await expect(page.getByText("On Account").first()).toBeVisible();
        await expect(
            page.getByRole("button", { name: /Send WhatsApp Reminder/i }),
        ).toBeVisible();
        await expect(page.getByText("142d Overdue").first()).toBeVisible();
        await expect(page.getByText("42d Overdue").first()).toBeVisible();
        await assertNoHorizontalOverflow(page, `${vp}:Receivables Ageing`);

        await visitAndVerifyPage(
            page,
            `${base}/reminders`,
            collector,
            `${vp}:Reminders Hub`,
        );

        // 8. Hub 7: Encrypted Cloud Backups & Team Access
        await visitAndVerifyPage(
            page,
            `${base}/backups`,
            collector,
            `${vp}:Cloud Backups`,
        );
        await expect(
            page.locator(
                `a[href="http://127.0.0.1:19450/restore?backup_uuid=${state.backupUuid}"]`,
            ),
        ).toBeVisible();
        await expect(
            page.getByText(state.backupUuid.slice(0, 12)).first(),
        ).toBeVisible();
        await assertNoHorizontalOverflow(page, `${vp}:Cloud Backups`);
        await saveNamedScreenshot(page, `${vp}-cloud-backups.png`);

        await visitAndVerifyPage(
            page,
            `${base}/team-access`,
            collector,
            `${vp}:Team Access`,
        );
        await expect(
            page
                .locator("table")
                .getByText(state.shopManager.email, { exact: true }),
        ).toBeVisible();

        collector.assertClean(`${vp}:Super Admin Final`);
    });

    test("Shop Manager verifies sidebar visibility, all 7 safe hubs, locale switch, hidden danger actions, and 403/401 direct POST RBAC enforcement", async ({
        browser,
    }, testInfo) => {
        const vp = testInfo.project.name;
        const context = await browser.newContext({
            viewport:
                vp === "mobile"
                    ? { width: 390, height: 844 }
                    : { width: 1280, height: 800 },
            isMobile: vp === "mobile",
            hasTouch: vp === "mobile",
        });
        const page = await context.newPage();
        const collector = attachStrictErrorCollectors(page);

        try {
            await loginAdmin(
                page,
                state.adminUrlPrefix,
                state.shopManager.email,
                state.shopManager.password,
            );

            // Confirm Tally Live Sync sidebar section is visible for Shop Manager
            await visitAndVerifyPage(
                page,
                base,
                collector,
                `${vp}:ShopManager Dashboard`,
            );

            if (vp === "desktop") {
                const tallySidebarGroup = page.locator(
                    '[data-desktop-sidebar-group="tally_sync"]',
                );
                await expect(tallySidebarGroup).toBeVisible();
                await expect(
                    page
                        .locator('nav[aria-label="Admin primary navigation"]')
                        .getByText("Tally Live Sync")
                        .first(),
                ).toBeVisible();
            } else {
                const menuButton = page
                    .getByRole("button", { name: "Open navigation menu" })
                    .first();
                await expect(menuButton).toBeVisible();
                await menuButton.click();

                const mobileNav = page.locator(
                    'nav[aria-label="Mobile admin navigation"]',
                );
                await expect(
                    mobileNav.getByText("Tally Live Sync").first(),
                ).toBeVisible({ timeout: 10000 });

                await page
                    .locator(
                        '#admin-mobile-nav-drawer aside button[aria-label="Close navigation menu"]',
                    )
                    .click();
                await expect(mobileNav).toBeHidden({ timeout: 10000 });
            }

            await waitForChartMounted(page, "tally-pulse-sales-collections");
            await assertNoHorizontalOverflow(
                page,
                `${vp}:ShopManager Dashboard`,
            );

            // Locale switcher works for Shop Manager
            const switcher = page.locator('[aria-label="Language Switcher"]');
            await Promise.all([
                page.waitForNavigation({ waitUntil: "networkidle" }),
                switcher.getByRole("button", { name: "Hinglish" }).click(),
            ]);
            await expect(page.locator("h1")).toContainText(
                "Tally Live Hisab-Kitab",
            );
            await expect(page.locator("html")).toHaveAttribute("lang", "en");

            await Promise.all([
                page.waitForNavigation({ waitUntil: "networkidle" }),
                switcher.getByRole("button", { name: "हिन्दी" }).click(),
            ]);
            await expect(page.locator("h1")).toContainText(
                "टैली लाइव हिसाब-किताब",
            );
            await expect(page.locator("html")).toHaveAttribute("lang", "hi_IN");

            await Promise.all([
                page.waitForNavigation({ waitUntil: "networkidle" }),
                switcher.getByRole("button", { name: "EN" }).click(),
            ]);
            await expect(page.locator("html")).toHaveAttribute("lang", "en");

            // All remaining safe hubs load 200 OK with danger UI hidden
            await visitAndVerifyPage(
                page,
                `${base}/setup`,
                collector,
                `${vp}:ShopManager Setup`,
            );
            await expect(
                page.locator('form[action*="/rotate-token"]'),
            ).toHaveCount(0);
            await expect(page.locator('form[action*="/revoke"]')).toHaveCount(0);
            await expect(page.locator('form[action*="/purge"]')).toHaveCount(0);

            await visitAndVerifyPage(
                page,
                `${base}/vouchers`,
                collector,
                `${vp}:ShopManager Vouchers`,
            );
            await visitAndVerifyPage(
                page,
                `${base}/vouchers/create/compose`,
                collector,
                `${vp}:ShopManager Composer`,
            );
            await visitAndVerifyPage(
                page,
                `${base}/vouchers/${state.voucherId}`,
                collector,
                `${vp}:ShopManager Voucher Detail`,
            );
            await expect(
                page.locator('form[action*="/cancel-external"]'),
            ).toHaveCount(0);

            await visitAndVerifyPage(
                page,
                `${base}/reports`,
                collector,
                `${vp}:ShopManager Reports`,
            );
            await visitAndVerifyPage(
                page,
                `${base}/reports/view/profit_and_loss`,
                collector,
                `${vp}:ShopManager P&L`,
            );
            await visitAndVerifyPage(
                page,
                `${base}/reports/view/gst_summary`,
                collector,
                `${vp}:ShopManager GST`,
            );

            await visitAndVerifyPage(
                page,
                `${base}/stock`,
                collector,
                `${vp}:ShopManager Stock`,
            );
            await visitAndVerifyPage(
                page,
                `${base}/stock/mapping`,
                collector,
                `${vp}:ShopManager Stock Mapping`,
            );
            await expect(
                page.locator('form[action*="/price-override"]'),
            ).toHaveCount(0);

            await visitAndVerifyPage(
                page,
                `${base}/parties`,
                collector,
                `${vp}:ShopManager Parties`,
            );
            await visitAndVerifyPage(
                page,
                `${base}/receivables`,
                collector,
                `${vp}:ShopManager Receivables`,
            );
            await visitAndVerifyPage(
                page,
                `${base}/backups`,
                collector,
                `${vp}:ShopManager Backups`,
            );
            await visitAndVerifyPage(
                page,
                `${base}/team-access`,
                collector,
                `${vp}:ShopManager Team Access`,
            );

            collector.assertClean(`${vp}:ShopManager Safe Hubs`);

            // Direct POST/DELETE RBAC Enforcement on Super-Admin danger endpoints
            const csrf = await getCsrfToken(page);
            const headers = {
                "X-CSRF-TOKEN": csrf,
                Accept: "application/json",
            };

            const purgeRes = await page.request.delete(
                `${base}/companies/${state.companyId}/purge`,
                { headers },
            );
            expect(
                [401, 403],
                `Purge expected 401/403, got ${purgeRes.status()}`,
            ).toContain(purgeRes.status());

            const rotateRes = await page.request.post(
                `${base}/setup/agents/${state.agentId}/rotate-token`,
                { headers },
            );
            expect(
                [401, 403],
                `Rotate Token expected 401/403, got ${rotateRes.status()}`,
            ).toContain(rotateRes.status());

            const revokeRes = await page.request.post(
                `${base}/setup/agents/${state.agentId}/revoke`,
                { headers },
            );
            expect(
                [401, 403],
                `Revoke Agent expected 401/403, got ${revokeRes.status()}`,
            ).toContain(revokeRes.status());

            const cancelExtRes = await page.request.post(
                `${base}/vouchers/${state.voucherId}/cancel-external`,
                {
                    headers,
                    data: {
                        company_id: state.companyId,
                        reason: "RBAC test",
                    },
                },
            );
            expect(
                [401, 403],
                `Cancel External expected 401/403, got ${cancelExtRes.status()}`,
            ).toContain(cancelExtRes.status());

            const priceOverrideRes = await page.request.post(
                `${base}/stock/mapping/price-override`,
                {
                    headers,
                    data: {
                        company_id: state.companyId,
                        auto_sync_price: true,
                    },
                },
            );
            expect(
                [401, 403],
                `Price Override expected 401/403, got ${priceOverrideRes.status()}`,
            ).toContain(priceOverrideRes.status());

            // Controller-level explicit 403 checks on routes Shop Manager CAN reach via ACL
            const policyEscalateRes = await page.request.post(
                `${base}/setup/policy`,
                {
                    headers,
                    data: {
                        company_id: state.companyId,
                        allow_cancel_external_vouchers: true,
                        auto_sync_price: true,
                    },
                },
            );
            expect(policyEscalateRes.status()).toBe(403);

            const decryptXmlRes = await page.request.get(
                `${base}/audit-logs/${state.auditLogId}/xml`,
                { headers },
            );
            expect(decryptXmlRes.status()).toBe(403);
        } finally {
            await context.close();
        }
    });
});
