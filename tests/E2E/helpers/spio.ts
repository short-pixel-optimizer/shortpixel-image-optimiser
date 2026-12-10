/**
 * Client for the spio-e2e/v1 test-support REST API (see
 * tests/E2E/mu-plugins/spio-e2e-support.php) plus SPIO-specific page
 * helpers (CustomEvent waits, admin URLs).
 */
import { expect, type APIRequestContext, type Locator, type Page } from '@playwright/test';

export type MockKnobs = Partial<{
	forceStatusCode: number | null;
	malformedBody: string | null;
	wpErrorMessage: string | null;
	waitingRounds: number;
	aiAddStatus: number | null;
	aiWaitingRounds: number;
	aiFields: Record<string, string>;
	/** api-status.php (key validation / quota): null = healthy, -401 invalid key, -403 quota exceeded. */
	apiStatusCode: number | null;
	/** free-sign-up-plugin (new-account onboarding): 'success' (fresh key) | 'existing' | 'error'. */
	signupStatus: 'success' | 'existing' | 'error';
	/** api-status.php PlanType, e.g. 'Monthly' (default) or 'Unlimited AI'. */
	planType: string;
	/** api-status.php Unlimited flag: 'true' = unlimited optimization credits. Default 'false'. */
	unlimited: 'true' | 'false';
}>;

/** Status codes the mock ShortPixel API understands (mirror of the mu-plugin constants). */
export const ApiCode = {
	SUCCESS: 2,
	WAITING: 1,
	INVALID_URL: -102,
	UNREACHABLE: -106,
	INVALID_KEY: -401,
	QUOTA_EXCEEDED: -403,
} as const;

export type MockRequest = { time: string; url: string; path: string; request: unknown };

/** One queue's counters as the bulk screen receives them (raw, unformatted). */
export type BulkQueueStats = {
	is_preparing: boolean;
	is_running: boolean;
	is_finished: boolean;
	in_queue: number | string;
	in_process: number | string;
	done: number | string;
	bulk_running: boolean;
};

/** GET bulk-status: QueueController::getStartupData(false). */
export type BulkStatus = {
	media: { stats: BulkQueueStats };
	custom: { stats: BulkQueueStats };
};

export type AttachmentStatus = {
	id: number;
	optimized: boolean | null;
	attached_file: string;
	alt: string;
	file: string | null;
};

/**
 * Headers for EVERY request made from Node (a Playwright request context)
 * to the WordPress container.
 *
 * Playwright's request client shares one keep-alive HTTP agent per worker
 * process, while Apache in the container closes idle keep-alive connections
 * after 5 s (`KeepAliveTimeout 5`). A socket that sat idle while a test
 * drove the browser can be closed by Apache at the very moment the next
 * support call reuses it — the request dies with "socket hang up"
 * (ECONNRESET) before a single byte reaches WordPress. Chromium retries that
 * race transparently; Node does not, and with retries: 0 the test goes red
 * (seen once in a 3× stability run: `reset` failing in 37 ms).
 * `Connection: close` gives every request a fresh socket, which removes the
 * race instead of retrying past it.
 */
export const NO_KEEPALIVE_HEADERS = { Connection: 'close' } as const;

/**
 * Run an action that makes the PAGE navigate itself, and wait for the new
 * document.
 *
 * Use this instead of `page.waitForURL(...)` whenever the target URL may
 * already match the current one — a reload, or a form that posts back to
 * the same admin page. waitForURL resolves IMMEDIATELY in that case, so the
 * wait returns before the navigation starts and every assertion after it
 * races the page swap. That has failed CI runs: a bulk panel
 * assertion straddled the reload (class seen, then gone), and a follow-up
 * `page.goto` was refused with "interrupted by another navigation". The
 * `load` event is the real document load and cannot resolve early.
 */
export async function withSelfReload(
	page: Page,
	action: () => Promise<unknown>,
	timeoutMs = 30_000,
): Promise<void> {
	const loaded = page.waitForEvent('load', { timeout: timeoutMs });
	await action();
	await loaded;
}

export class SpioSupport {
	private readonly token = process.env.E2E_TOKEN || 'spio-e2e-local';

	constructor(private readonly request: APIRequestContext, private readonly baseURL: string) {}

	private url(route: string): string {
		// ?rest_route= works regardless of the permalink structure.
		return `${this.baseURL}/?rest_route=/spio-e2e/v1/${route}`;
	}

	private async post<T = unknown>(route: string, data?: unknown): Promise<T> {
		const response = await this.request.post(this.url(route), {
			data: data ?? {},
			headers: { ...NO_KEEPALIVE_HEADERS, 'X-SPIO-E2E-TOKEN': this.token },
		});
		expect(response.ok(), `support endpoint ${route}: HTTP ${response.status()} ${await response.text()}`).toBe(true);
		return (await response.json()) as T;
	}

	private async get<T = unknown>(route: string): Promise<T> {
		const response = await this.request.get(this.url(route), {
			headers: { ...NO_KEEPALIVE_HEADERS, 'X-SPIO-E2E-TOKEN': this.token },
		});
		expect(response.ok(), `support endpoint ${route}: HTTP ${response.status()} ${await response.text()}`).toBe(true);
		return (await response.json()) as T;
	}

	/** Wipe content + SPIO tables + mock state + hostile snippets, then re-seed. */
	reset(): Promise<{ ok: boolean }> {
		return this.post('reset');
	}

	/** Re-apply the healthy-install baseline without wiping content. */
	seed(): Promise<{ ok: boolean }> {
		return this.post('seed');
	}

	/** Set SPIO settings (wpSPIO()->settings()->key = value). */
	setSettings(settings: Record<string, unknown>): Promise<{ ok: boolean }> {
		return this.post('settings', settings);
	}

	/** Read the persisted spio_settings option (server-side truth for save tests). */
	getSettings(): Promise<Record<string, unknown>> {
		return this.get('settings');
	}

	/**
	 * True when the site's WordPress core is at least `major.minor`
	 * (for example `wpAtLeast(7, 2)`), for expectations that follow a
	 * change in core behaviour.
	 */
	async wpAtLeast(major: number, minor: number): Promise<boolean> {
		const { version } = await this.get<{ version: string }>('wp-version');
		const [siteMajor, siteMinor] = version.split('.').map((part) => parseInt(part, 10) || 0);
		return siteMajor > major || (siteMajor === major && siteMinor >= minor);
	}

	/** update_option(name, value). */
	setOption(name: string, value: unknown): Promise<{ ok: boolean }> {
		return this.post('option', { name, value });
	}

	/**
	 * Upload tests/fixtures/<name> as a real attachment, optionally under
	 * another filename (`as`, same extension). WordPress's own naming rules
	 * still apply to `as` (wp_unique_filename: e.g. "-1" is appended to a
	 * name ending in -scaled / -rotated / -WxH).
	 */
	uploadFixture(name: string, as?: string): Promise<{ id: number; url: string; file: string }> {
		return this.post('fixture', as ? { name, as } : { name });
	}

	/**
	 * Server-side bulk/queue state: the same startup data screen-bulk.js
	 * branches on when choosing which panel to show. Wait on this (not on a
	 * page load) whenever a test needs the bulk to be genuinely over.
	 */
	bulkStatus(): Promise<BulkStatus> {
		return this.get('bulk-status');
	}

	/** Server-side truth about one attachment. */
	attachment(id: number): Promise<AttachmentStatus> {
		return this.get(`attachment/${id}`);
	}

	/** Create a published post; `image_id` builds a Gutenberg core/image block for that attachment. */
	createPost(args: { content?: string; image_id?: number; alt?: string; title?: string; status?: string }): Promise<{
		id: number;
		edit_url: string;
		url: string;
		content: string;
	}> {
		return this.post('post', args);
	}

	/** Raw post_content as stored (cache-busted). */
	getPost(id: number): Promise<{ id: number; content: string; status: string; title: string }> {
		return this.get(`post/${id}`);
	}

	/** Seed a Custom Media folder under uploads with fixture copies; returns the picker relpath. */
	createCustomFolder(args: { name?: string; fixtures?: string[] } = {}): Promise<{ path: string; relpath: string; files: string[] }> {
		return this.post('custom-folder', args);
	}

	/** Put the install into the no-key (onboarding) state or back to a verified key. */
	setKeyState(state: 'none' | 'verified', extra: { key?: string; redirectedSettings?: number } = {}): Promise<{ ok: boolean }> {
		return this.post('key', { state, ...extra });
	}

	/** Age every queue row past ShortQ's process_timeout. */
	backdateQueue(): Promise<{ ok: boolean; rows: number }> {
		return this.post('queue/backdate');
	}

	/** Merge knobs into the mock ShortPixel API. */
	setMock(knobs: MockKnobs): Promise<{ ok: boolean; knobs: MockKnobs }> {
		return this.post('mock', knobs);
	}

	resetMock(): Promise<{ ok: boolean }> {
		return this.post('mock/reset');
	}

	/** The mock's log of intercepted *.shortpixel.com requests. */
	mockRequests(): Promise<MockRequest[]> {
		return this.get('mock/requests');
	}

	/** Enable hostile third-party snippets (names from mu-plugins/hostile-snippets/). */
	setHostileSnippets(snippets: string[]): Promise<{ ok: boolean }> {
		return this.post('hostile', { snippets });
	}
}

/** wp-admin URLs of the SPIO screens (relative to baseURL). */
export const adminUrls = {
	dashboard: '/wp-admin/',
	settings: '/wp-admin/options-general.php?page=wp-shortpixel-settings',
	bulk: '/wp-admin/upload.php?page=wp-short-pixel-bulk',
	customMedia: '/wp-admin/upload.php?page=wp-short-pixel-custom',
	mediaList: '/wp-admin/upload.php?mode=list',
	mediaGrid: '/wp-admin/upload.php?mode=grid',
	editAttachment: (id: number) => `/wp-admin/post.php?post=${id}&action=edit`,
	editPost: (id: number) => `/wp-admin/post.php?post=${id}&action=edit`,
};

/**
 * Run `action` and wait for SPIO to dispatch the named window CustomEvent
 * (e.g. 'shortpixel.processor.responseHandled'). The listener is installed
 * BEFORE the action runs so the event cannot be missed — the anti-flake
 * replacement for arbitrary sleeps.
 */
export async function withSpioEvent<T>(
	page: Page,
	eventName: string,
	action: () => Promise<T>,
	timeoutMs = 30_000,
): Promise<T> {
	const waiter = page.evaluate(
		([name, timeout]) =>
			new Promise<boolean>((resolve, reject) => {
				const timer = setTimeout(() => reject(new Error(`timed out waiting for window event "${name}"`)), timeout);
				window.addEventListener(
					name,
					() => {
						clearTimeout(timer);
						resolve(true);
					},
					{ once: true },
				);
			}),
		[eventName, timeoutMs] as const,
	);
	const result = await action();
	await waiter;
	return result;
}

/**
 * Stylesheet-collapse check: the settings UI is built from custom HTML
 * elements (<settinglist>, <setting>, <gridbox>…) that have NO user-agent
 * styling. If shortpixel-settings.css fails to load they render inline and
 * the page collapses to a wall of text — assert a sample element is styled.
 */
export async function expectSettingsStylesheetApplied(page: Page): Promise<void> {
	const display = await page.evaluate(() => {
		const el = document.querySelector('settinglist, setting, gridbox');
		return el ? getComputedStyle(el).display : 'no-custom-element-found';
	});
	expect(display, 'custom settings elements must be styled by shortpixel-settings.css').not.toBe('inline');
	expect(display).not.toBe('no-custom-element-found');
}

/**
 * Set a checkbox/radio that is VISUALLY HIDDEN behind a custom control
 * (SPIO's `<switch>` toggles, the compression radios, the bulk error-box
 * toggle): Playwright's check() cannot click a display:none input, so flip
 * it in the DOM and dispatch the events the plugin's JS listens for.
 */
export async function setChecked(locator: Locator, on: boolean): Promise<void> {
	await locator.evaluate((el, value) => {
		const input = el as HTMLInputElement;
		if (input.checked !== value) {
			input.checked = value;
			input.dispatchEvent(new Event('input', { bubbles: true }));
			input.dispatchEvent(new Event('change', { bubbles: true }));
		}
	}, on);
	if (on) {
		await expect(locator).toBeChecked();
	} else {
		await expect(locator).not.toBeChecked();
	}
}

/** Cheap layout sanity: the document never scrolls horizontally. */
export async function expectNoHorizontalOverflow(page: Page): Promise<void> {
	const overflow = await page.evaluate(() => ({
		scrollWidth: document.documentElement.scrollWidth,
		clientWidth: document.documentElement.clientWidth,
	}));
	expect(overflow.scrollWidth, `horizontal overflow: scrollWidth ${overflow.scrollWidth} > clientWidth ${overflow.clientWidth}`)
		.toBeLessThanOrEqual(overflow.clientWidth + 1);
}
