/**
 * Logger debug box (build/shortpixel/log/src/view-debug-box.php).
 *
 * An administrator who adds `SHORTPIXEL_DEBUG` to an admin URL switches
 * logging on for that page load; the logger then prints a small draggable
 * box in the admin footer with a link that shows the log. Support asks users
 * to open pages this way, so the box must render cleanly: the template is
 * included from `admin_footer`, enqueues jQuery UI draggable itself and
 * must not print PHP notices into the page.
 *
 * The console-error tripwire stays on: a script error in the box's inline
 * script (for example draggable not loaded) fails the test.
 */
import { test, expect } from '../fixtures';
import { adminUrls } from '../helpers/spio';

const BOX = '.sp_debug_box';

test.describe('Logger debug box', () => {
	test.beforeEach(async ({ spio }) => {
		await spio.reset();
	});

	test('SHORTPIXEL_DEBUG in the URL shows a draggable box', async ({ page }) => {
		await page.goto(adminUrls.mediaList + '&SHORTPIXEL_DEBUG=4');

		const box = page.locator(BOX);
		await expect(box).toHaveCount(1);
		await expect(box).toBeVisible();
		await expect(box.locator('.header')).toContainText('Debug Box');

		// The template printed nothing but the box: no PHP notice leaked into the footer.
		const footerText = await page.locator('#wpfooter, ' + BOX).allInnerTexts();
		expect(footerText.join('\n'), 'no PHP notice next to the box').not.toMatch(/(Warning|Notice|Deprecated|Fatal error):/);

		// SENTINEL: the template's own enqueue brought jQuery UI draggable in.
		expect(
			await page.evaluate(() => typeof (window as any).jQuery?.fn?.draggable),
			'sentinel: jQuery UI draggable is loaded',
		).toBe('function');
		await expect(box, 'the inline script made the box draggable').toHaveClass(/ui-draggable/);

		// Dragging the header moves the box.
		const before = await box.boundingBox();
		const header = await box.locator('.header').boundingBox();
		await page.mouse.move(header!.x + 10, header!.y + 10);
		await page.mouse.down();
		await page.mouse.move(header!.x - 190, header!.y + 90, { steps: 8 });
		await page.mouse.up();
		const after = await box.boundingBox();
		expect(Math.round(before!.x - after!.x), 'the box followed the mouse to the left').toBeGreaterThan(150);
	});

	/**
	 * The "Logfile" link opens the log through the `ShortPixel-log` AJAX action
	 * with the key of the log. Only an administrator with the right key can
	 * read it, and the log file itself (a guarded PHP file in
	 * uploads/ShortpixelBackups/log) shows nothing when requested directly.
	 */
	test('the Logfile link shows the log to an administrator only', async ({ page, playwright }) => {
		await page.goto(adminUrls.mediaList + '&SHORTPIXEL_DEBUG=4');

		const link = page.locator(BOX).locator('a', { hasText: 'Logfile' });
		// SENTINEL: the box and its link are there.
		await expect(link).toHaveCount(1);

		const href = (await link.getAttribute('href'))!;
		expect(href, 'a plain http(s) URL of the AJAX action, with a key').toMatch(
			/^https?:\/\/.+\/wp-admin\/admin-ajax\.php\?action=ShortPixel-log&key=[a-f0-9]{32}&/,
		);

		const log = await page.request.get(href);
		expect(log.status()).toBe(200);
		expect(log.headers()['content-type']).toContain('text/plain');
		const text = await log.text();
		expect(text, 'the log has entries').toMatch(/\[ \d{4}-\d\d-\d\d /);
		expect(text, 'the exit() guard is not part of the output').not.toContain('<?php');

		const wrongKey = await page.request.get(href.replace(/key=[a-f0-9]{32}/, 'key=' + '0'.repeat(32)));
		expect(wrongKey.status(), 'a wrong key is refused').toBe(403);

		// A visitor: same link, no login.
		const visitor = await playwright.request.newContext({ storageState: { cookies: [], origins: [] } });
		const refused = await visitor.get(href);
		expect(refused.ok(), 'the link does not work without a login').toBe(false);
		expect(await refused.text()).not.toMatch(/\[ \d{4}-\d\d-\d\d /);

		for (const file of ['shortpixel-current.php', 'shortpixel-current-key.php']) {
			const direct = await visitor.get(new URL('/wp-content/uploads/ShortpixelBackups/log/' + file, href).href);
			expect(direct.ok() ? await direct.text() : '', `${file} shows nothing`).toBe('');
		}
		await visitor.dispose();
	});

	test('without SHORTPIXEL_DEBUG the box is not printed', async ({ page }) => {
		await page.goto(adminUrls.mediaList);
		await expect(page.locator('#wpfooter')).toBeAttached();
		await expect(page.locator(BOX)).toHaveCount(0);
	});
});
