<?php
/**
 * CDN delivery versus image URLs that are already CDN URLs.
 *
 * CDNController rewrites the image URLs of the finished page to
 * `<CDN domain>/<arguments>/<host>/<path>`. The plugin never stores such a
 * URL, but a page can still hold one before the rewriter runs: an editor
 * that saves the HTML of a rendered page (a front-end page builder) stores
 * what the rewriter produced. Such a URL must be left alone; a second
 * prefix costs a CDN redirect per layer, and the layers pile up in stored
 * content with every such save.
 *
 * The tests run whole pages through CDNController::processFront(), with a
 * custom CDN host on a subdomain of the site (`media.example.org` for
 * `www.example.org`), the shape hosting companies set up.
 *
 * What is covered:
 *  - the control: a local image gets exactly one prefix;
 *  - the forms that are recognised and left alone;
 *  - pinned: the forms that get a second prefix, and old comma-style CDN
 *    URLs inside a srcset, which come out broken.
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Controller\Front\CDNController;

class CdnAlreadyRewrittenUrlsTest extends SPIO_IntegrationTestCase {

	const CDN_DOMAIN  = 'https://media.example.org/spio/';
	const SITE_URL    = 'https://www.example.org';
	const SITE_DOMAIN = 'example.org';
	const LOCAL_IMAGE = 'www.example.org/wp-content/uploads/a.jpg';

	/** A CDN URL without scheme, as versions before the `+` separator wrote it. */
	const REWRITTEN_COMMA = 'media.example.org/spio/ret_img,q_cdnize,to_webp,s_webp/www.example.org/wp-content/uploads/a.jpg';

	/** The same CDN URL with the current `+` separator. */
	const REWRITTEN_PLUS = 'media.example.org/spio/ret_img+q_cdnize+to_webp+s_webp/www.example.org/wp-content/uploads/a.jpg';

	public function set_up() {
		parent::set_up();
		$settings             = \wpSPIO()->settings();
		$settings->createWebp = 1;
		$settings->createAvif = 0;
	}

	// -------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------

	/**
	 * Run a page through the CDN rewriter.
	 *
	 * The controller is built without its constructor (no output buffer, no
	 * hooks) and given the exclusion list CDNController::init() sets.
	 *
	 * @param string $html       The page.
	 * @param string $cdn_domain The configured CDN domain.
	 * @return string The rewritten page.
	 */
	private function cdnRewrite( string $html, string $cdn_domain = self::CDN_DOMAIN ): string {
		$ref        = new ReflectionClass( CDNController::class );
		$controller = $ref->newInstanceWithoutConstructor();
		$values     = array(
			'cdn_domain'       => $cdn_domain,
			'site_url'         => self::SITE_URL,
			'site_domain'      => self::SITE_DOMAIN,
			// Same list as CDNController::init().
			'regex_exclusions' => array(
				'*gravatar.com*',
				'/data:image\/.*/',
				'*' . $cdn_domain . '*',
				'*/wp-admin/js*',
				'*/wp-admin/css*',
				'*/wp-includes/js*',
				'*/wp-includes/css*',
				'*admin-ajax.php*',
			),
			'content_is_json'  => false,
		);

		foreach ( $values as $name => $value ) {
			$owner = $ref;
			while ( ! $owner->hasProperty( $name ) ) {
				$owner = $owner->getParentClass();
			}
			$property = $owner->getProperty( $name );
			$property->setAccessible( true );
			$property->setValue( $controller, $value );
		}

		$method = $ref->getMethod( 'processFront' );
		$method->setAccessible( true );
		return (string) $method->invoke( $controller, $html );
	}

	/** Number of CDN prefixes in a page; escaped slashes count too. */
	private function prefixCount( string $html ): int {
		return substr_count( str_replace( '\\/', '/', $html ), '/spio/' );
	}

	/**
	 * Assert that $rewritten (a CDN URL without scheme) got a second CDN
	 * prefix of $cdn_domain in front of it.
	 */
	private function assertWrappedAgain( string $rewritten, string $output, string $cdn_domain = self::CDN_DOMAIN ): void {
		$pattern = '#' . preg_quote( $cdn_domain, '#' ) . '[^/"\s]+/' . preg_quote( $rewritten, '#' ) . '#';
		$this->assertMatchesRegularExpression( $pattern, $output, 'Pinned: fixed? The URL keeps its single CDN prefix — flip this pin.' );
		$this->assertSame( 2, $this->prefixCount( $output ), 'Pinned: the URL now carries two CDN prefixes.' );
	}

	// -------------------------------------------------------------------
	// Control and the forms that are recognised
	// -------------------------------------------------------------------

	/** Control: a local image gets exactly one CDN prefix, with the `+` separator. */
	public function test_local_image_gets_exactly_one_cdn_prefix() {
		$output = $this->cdnRewrite( '<p><img src="https://' . self::LOCAL_IMAGE . '"></p>' );

		$this->assertSame( '<p><img src="https://' . self::REWRITTEN_PLUS . '"></p>', $output );
		$this->assertSame( 1, $this->prefixCount( $output ) );
	}

	/** Pages whose image URL is already a CDN URL in a form the rewriter recognises. */
	public function recognisedCdnUrlPages(): array {
		return array(
			'img, comma separator'            => array( '<p><img src="https://' . self::REWRITTEN_COMMA . '"></p>' ),
			'img, plus separator'             => array( '<p><img src="https://' . self::REWRITTEN_PLUS . '"></p>' ),
			'img with a query string'         => array( '<p><img src="https://' . self::REWRITTEN_COMMA . '?a=1&amp;b=2"></p>' ),
			'inline background'               => array( '<div style="background-image:url(https://' . self::REWRITTEN_COMMA . ')"></div>' ),
			'whole response is JSON'          => array( '{"html":"<img src=\"https:\/\/' . str_replace( '/', '\\/', self::REWRITTEN_COMMA ) . '\">"}' ),
			'plus separator inside a srcset'  => array( '<p><img src="https://' . self::REWRITTEN_PLUS . '" srcset="https://' . self::REWRITTEN_PLUS . ' 300w, https://' . self::REWRITTEN_PLUS . ' 600w"></p>' ),
		);
	}

	/**
	 * An https URL that starts with the configured CDN domain is left alone:
	 * the page comes back byte for byte.
	 *
	 * @dataProvider recognisedCdnUrlPages
	 */
	public function test_recognised_cdn_url_is_left_alone( string $page ) {
		$this->assertGreaterThan( 0, $this->prefixCount( $page ), 'Sentinel: the page holds a CDN URL.' );

		$this->assertSame( $page, $this->cdnRewrite( $page ) );
	}

	/** A third-party CDN URL with commas, in a srcset, is not ours and is left alone. */
	public function test_third_party_url_with_commas_in_a_srcset_is_left_alone() {
		$url  = 'https://res.cloudinary.com/demo/image/upload/w_300,h_200/a.jpg';
		$page = '<p><img src="' . $url . '" srcset="' . $url . ' 300w, https://res.cloudinary.com/demo/image/upload/w_600,h_400/a.jpg 600w"></p>';

		$this->assertSame( $page, $this->cdnRewrite( $page ) );
	}

	// -------------------------------------------------------------------
	// Pinned: forms that get a second prefix
	// -------------------------------------------------------------------

	/** Already-rewritten URLs in a form the exclusion does not match. `%s` is the CDN URL without scheme. */
	public function unrecognisedCdnUrlForms(): array {
		return array(
			'protocol-relative' => array( '//%s', self::REWRITTEN_COMMA ),
			'http scheme'       => array( 'http://%s', self::REWRITTEN_COMMA ),
			'host in capitals'  => array( 'https://%s', 'MEDIA.example.org/spio/ret_img,q_cdnize,to_webp,s_webp/www.example.org/wp-content/uploads/a.jpg' ),
		);
	}

	/**
	 * Pins a known defect: an already-rewritten URL is only recognised when
	 * it is written exactly like the configured CDN domain. The exclusion
	 * is a literal match of that domain, `https://` included, against the
	 * URL as it stands in the page; a protocol-relative URL, an `http://`
	 * URL or a host in other letter case is not matched. It then passes
	 * filterOtherDomains(), because the site domain is part of its path,
	 * and gets a second CDN prefix.
	 * @todo See CDNController::init() and PageConverter::filterOtherDomains():
	 *       recognise a CDN URL from the parsed URL (CDN host in any scheme
	 *       and letter case, or a path that starts with the CDN path and
	 *       argument block) and compare hosts instead of searching the
	 *       whole URL for the site domain.
	 * When fixed, this test fails; flip it: the page comes back unchanged.
	 *
	 * @dataProvider unrecognisedCdnUrlForms
	 */
	public function test_cdn_url_in_another_form_is_wrapped_again_pinned_for_deferred_fix( string $form, string $rewritten ) {
		$page = '<p><img src="' . sprintf( $form, $rewritten ) . '"></p>';
		$this->assertSame( 1, $this->prefixCount( $page ), 'Sentinel: the URL carries one CDN prefix.' );

		$output = $this->cdnRewrite( $page );

		$this->assertWrappedAgain( $rewritten, $output );
	}

	/**
	 * An <img> printed as escaped markup inside a script (a JSON string in a
	 * normal HTML page, as sliders and galleries print it) is left alone: a
	 * parser reads its src with the escaped quotes as part of the address,
	 * and an address that holds a quote is not rewritten.
	 */
	public function test_cdn_url_in_escaped_script_markup_is_left_alone() {
		$escaped = str_replace( '/', '\\/', self::REWRITTEN_COMMA );
		$page    = '<script>var d = {"html":"<img src=\\"https:\\/\\/' . $escaped . '\\">"};</script><p>x</p>';
		$this->assertSame( 1, $this->prefixCount( $page ), 'Sentinel: the URL carries one CDN prefix.' );

		// SENTINEL: a JSON response with the same markup is recognised, so the escaping alone is not the cause.
		$json = '{"html":"<img src=\"https:\/\/' . $escaped . '\">"}';
		$this->assertSame( $json, $this->cdnRewrite( $json ), 'Sentinel: the same markup as a whole JSON response is left alone.' );

		$this->assertSame( $page, $this->cdnRewrite( $page ) );
	}

	/**
	 * Pins a known defect: the same escaped markup with single quotes around
	 * the src gets a second prefix on an already-rewritten URL. The address
	 * holds no quote, so it is not skipped; it stands in the page with
	 * escaped slashes (`https:\/\/…`), which the literal exclusion does not
	 * match, and the unescaped copy then passes filterOtherDomains().
	 * @todo See CDNController::init(): match the exclusion against the
	 *       cleaned URL, not the URL as written in the page.
	 * When fixed, this test fails; flip it: the page comes back unchanged.
	 */
	public function test_cdn_url_in_single_quoted_escaped_script_markup_is_wrapped_again_pinned_for_deferred_fix() {
		$escaped = str_replace( '/', '\\/', self::REWRITTEN_COMMA );
		$page    = '<script>var d = {"html":"<img src=\'https:\\/\\/' . $escaped . '\'>"};</script><p>x</p>';
		$this->assertSame( 1, $this->prefixCount( $page ), 'Sentinel: the URL carries one CDN prefix.' );

		// SENTINEL: with unescaped slashes the same single-quoted markup is recognised, so the quotes alone are not the cause.
		$plain = '<script>var d = {"html":"<img src=\'https://' . self::REWRITTEN_COMMA . '\'>"};</script><p>x</p>';
		$this->assertSame( $plain, $this->cdnRewrite( $plain ), 'Sentinel: the same markup with unescaped slashes is left alone.' );

		$output = $this->cdnRewrite( $page );

		$this->assertWrappedAgain( self::REWRITTEN_COMMA, $output );
	}

	/** A stored CDN URL and the CDN domain configured now: the two differ. */
	public function previousCdnDomainCases(): array {
		return array(
			'stored with the default domain, custom domain now' => array(
				'spcdn.shortpixel.ai/spio/ret_img,q_cdnize,to_webp,s_webp/www.example.org/wp-content/uploads/a.jpg',
				self::CDN_DOMAIN,
			),
			'stored with a custom domain, default domain now'   => array(
				self::REWRITTEN_COMMA,
				'https://spcdn.shortpixel.ai/spio/',
			),
		);
	}

	/**
	 * Pins a known defect: after the CDN domain setting changes, a URL that
	 * was rewritten with the previous CDN domain gets the new prefix in
	 * front of the old one. Only the domain configured now is excluded, and
	 * filterOtherDomains() keeps the old URL because the site domain is
	 * part of its path, although its host is another one.
	 * @todo See PageConverter::filterOtherDomains(): compare the host of the
	 *       URL with the site domain; and recognise our own CDN path and
	 *       argument block on any host (see CDNController::init()).
	 * When fixed, this test fails; flip it: the page comes back unchanged.
	 *
	 * @dataProvider previousCdnDomainCases
	 */
	public function test_url_of_a_previous_cdn_domain_is_wrapped_again_pinned_for_deferred_fix( string $rewritten, string $cdn_domain_now ) {
		$page = '<p><img src="https://' . $rewritten . '"></p>';
		$this->assertStringNotContainsString( $cdn_domain_now, $page, 'Sentinel: the stored URL uses another CDN domain than the one configured now.' );
		$this->assertSame( 1, $this->prefixCount( $page ), 'Sentinel: the URL carries one CDN prefix.' );

		$output = $this->cdnRewrite( $page, $cdn_domain_now );

		$this->assertWrappedAgain( $rewritten, $output, $cdn_domain_now );
	}

	// -------------------------------------------------------------------
	// Pinned: comma-style CDN URLs inside a srcset
	// -------------------------------------------------------------------

	/**
	 * Pins a known defect: a srcset that holds CDN URLs with the old comma
	 * separator (`…/ret_img,q_cdnize,to_webp,s_webp/…`) comes out broken.
	 * FrontImage::getImageData() splits the srcset on every comma, which
	 * cuts each URL into pieces. The last piece
	 * (`s_webp/www.example.org/…/a.jpg`) has no host, is taken for a
	 * relative URL and gets a CDN prefix, in the middle of the argument
	 * list of the URL it was cut from — in the srcset and in the src of the
	 * same tag.
	 * @todo See FrontImage::getImageData(): split the srcset as browsers do
	 *       (a comma ends a candidate only after a descriptor or before
	 *       whitespace), so a comma inside a URL does not split it.
	 * When fixed, this test fails; flip it: the page comes back unchanged.
	 */
	public function test_comma_style_cdn_urls_in_a_srcset_come_out_broken_pinned_for_deferred_fix() {
		$url  = 'https://' . self::REWRITTEN_COMMA;
		$page = '<p><img src="' . $url . '" srcset="' . $url . ' 300w, ' . $url . ' 600w"></p>';

		// SENTINEL: without the srcset the same URL is recognised and left alone.
		$plain = '<p><img src="' . $url . '"></p>';
		$this->assertSame( $plain, $this->cdnRewrite( $plain ), 'Sentinel: the URL on its own is left alone.' );

		$output = $this->cdnRewrite( $page );

		$this->assertNotSame( $page, $output, 'Pinned: fixed? The page comes back unchanged — flip this pin.' );
		$this->assertStringNotContainsString( $url, $output, 'Pinned: no intact copy of the URL is left, in the src or in the srcset.' );
		$this->assertStringContainsString( 'ret_img,q_cdnize,to_webp,' . self::CDN_DOMAIN, $output, 'Pinned: a CDN prefix stands in the middle of the argument list.' );
	}
}
