import { expect, type Page, type Response } from "@playwright/test";
import fs from "fs";
import path from "path";

export interface TallyE2EState {
    adminUrlPrefix: string;
    superAdmin: {
        id: number;
        email: string;
        password: string;
    };
    shopManager: {
        id: number;
        email: string;
        password: string;
    };
    agentId: number;
    companyId: number;
    companyName: string;
    voucherId: number;
    voucherNumber: string;
    partyLedgerId: number;
    partyLedgerGuid: string;
    partyLedgerName: string;
    salesLedgerGuid: string;
    cgstLedgerGuid: string;
    sgstLedgerGuid: string;
    stockItemId: number;
    stockItemName: string;
    backupUuid: string;
    auditLogId: number;
}

export interface PageErrorCollector {
    consoleErrors: string[];
    vueProxyIssues: string[];
    pageErrors: string[];
    httpFailures: string[];
    assertClean: (contextLabel: string) => void;
    reset: () => void;
}

export function loadE2EState(): TallyE2EState {
    const stateFile =
        process.env.TALLY_E2E_STATE_FILE || "/tmp/tally_e2e_state.json";

    if (!fs.existsSync(stateFile)) {
        throw new Error(
            `Missing E2E seed state file at ${stateFile}. Run the seed script before executing Playwright.`,
        );
    }

    return JSON.parse(fs.readFileSync(stateFile, "utf-8")) as TallyE2EState;
}

export function attachStrictErrorCollectors(page: Page): PageErrorCollector {
    const consoleErrors: string[] = [];
    const vueProxyIssues: string[] = [];
    const pageErrors: string[] = [];
    const httpFailures: string[] = [];

    page.on("console", (msg) => {
        const text = msg.text();
        const type = msg.type();

        if (type === "error") {
            consoleErrors.push(text);
        }

        if (
            /\[Vue warn\]/i.test(text) ||
            /Maximum call stack size exceeded/i.test(text) ||
            /Proxy/i.test(text) && /chart|vue|trap|handler/i.test(text)
        ) {
            vueProxyIssues.push(`[${type}] ${text}`);
        }
    });

    page.on("pageerror", (err) => {
        pageErrors.push(`${err.name}: ${err.message}`);
    });

    page.on("response", (res: Response) => {
        const url = res.url();
        const status = res.status();

        if (url.includes("/tally-sync") && status >= 500) {
            httpFailures.push(`${status} ${res.request().method()} ${url}`);
        }
    });

    return {
        consoleErrors,
        vueProxyIssues,
        pageErrors,
        httpFailures,
        assertClean(contextLabel: string) {
            expect(
                consoleErrors,
                `Console errors on ${contextLabel}: ${consoleErrors.join(" | ")}`,
            ).toEqual([]);
            expect(
                vueProxyIssues,
                `Vue/Proxy warnings on ${contextLabel}: ${vueProxyIssues.join(" | ")}`,
            ).toEqual([]);
            expect(
                pageErrors,
                `Uncaught page errors on ${contextLabel}: ${pageErrors.join(" | ")}`,
            ).toEqual([]);
            expect(
                httpFailures,
                `5xx HTTP responses on ${contextLabel}: ${httpFailures.join(" | ")}`,
            ).toEqual([]);
        },
        reset() {
            consoleErrors.length = 0;
            vueProxyIssues.length = 0;
            pageErrors.length = 0;
            httpFailures.length = 0;
        },
    };
}

export async function loginAdmin(
    page: Page,
    adminPrefix: string,
    email: string,
    password: string,
): Promise<void> {
    await page.goto(`${adminPrefix}/login`, { waitUntil: "domcontentloaded" });
    await page.fill('input[name="email"]', email);
    await page.fill('input[name="password"]', password);
    await Promise.all([
        page.waitForURL((url) => !url.pathname.endsWith("/login"), {
            timeout: 25000,
        }),
        page.press('input[name="password"]', "Enter"),
    ]);
    await page.waitForLoadState("networkidle");
}

export async function visitAndVerifyPage(
    page: Page,
    urlPath: string,
    collector: PageErrorCollector,
    label: string,
): Promise<void> {
    const response = await page.goto(urlPath, { waitUntil: "networkidle" });

    expect(response, `Expected HTTP response for ${label}`).not.toBeNull();
    expect(
        response!.status(),
        `Expected 200 OK on ${label} (${urlPath})`,
    ).toBe(200);

    await assertNoHorizontalOverflow(page, label);
    collector.assertClean(label);
}

export async function assertNoHorizontalOverflow(
    page: Page,
    label: string,
): Promise<void> {
    const metrics = await page.evaluate(() => {
        const doc = document.documentElement;
        const innerWidth = window.innerWidth;
        const scrollWidth = doc.scrollWidth;

        const offenders: Array<{
            tag: string;
            className: string;
            right: number;
            width: number;
        }> = [];

        if (scrollWidth > innerWidth) {
            const nodes = Array.from(document.querySelectorAll("body *"));

            for (const el of nodes) {
                const rect = el.getBoundingClientRect();

                if (rect.width > 0 && rect.right > innerWidth + 1) {
                    const style = window.getComputedStyle(el);

                    if (
                        style.visibility !== "hidden" &&
                        style.display !== "none"
                    ) {
                        offenders.push({
                            tag: el.tagName.toLowerCase(),
                            className:
                                typeof el.className === "string"
                                    ? el.className.slice(0, 80)
                                    : "",
                            right: Math.round(rect.right),
                            width: Math.round(rect.width),
                        });
                    }
                }

                if (offenders.length >= 8) {
                    break;
                }
            }
        }

        return { innerWidth, scrollWidth, offenders };
    });

    expect(
        metrics.scrollWidth,
        `Horizontal overflow on ${label}: scrollWidth=${metrics.scrollWidth} > innerWidth=${metrics.innerWidth}. Offenders: ${JSON.stringify(metrics.offenders)}`,
    ).toBeLessThanOrEqual(metrics.innerWidth);
}

export async function waitForChartMounted(
    page: Page,
    canvasId: string,
): Promise<void> {
    const canvas = page.locator(`canvas#${canvasId}`);
    await expect(canvas).toBeVisible({ timeout: 15000 });

    await page.waitForFunction(
        (id) => {
            const el = document.getElementById(id) as HTMLCanvasElement | null;

            if (!el) {
                return false;
            }

            const rect = el.getBoundingClientRect();

            if (rect.width < 80 || rect.height < 80) {
                return false;
            }

            const chartCtor = (window as any).Chart;

            if (typeof chartCtor?.getChart === "function") {
                return Boolean(chartCtor.getChart(el));
            }

            return el.width > 0 && el.height > 0;
        },
        canvasId,
        { timeout: 15000 },
    );
}

export async function saveNamedScreenshot(
    page: Page,
    fileName: string,
): Promise<void> {
    const dir = process.env.TALLY_E2E_SCREENSHOT_DIR;

    if (!dir) {
        return;
    }

    fs.mkdirSync(dir, { recursive: true });
    await page.screenshot({
        path: path.join(dir, fileName),
        fullPage: false,
    });
}

export async function getCsrfToken(page: Page): Promise<string> {
    const token = await page.evaluate(() => {
        const meta = document.querySelector<HTMLMetaElement>(
            'meta[name="csrf-token"]',
        );

        if (meta?.content) {
            return meta.content;
        }

        const input = document.querySelector<HTMLInputElement>(
            'input[name="_token"]',
        );

        return input?.value || "";
    });

    expect(token.length, "Expected non-empty CSRF token on admin page").toBeGreaterThan(
        10,
    );

    return token;
}
