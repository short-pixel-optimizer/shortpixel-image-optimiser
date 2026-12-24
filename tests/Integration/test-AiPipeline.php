<?php
/**
 * AI Image SEO pipeline integration tests (mocked AI API).
 *
 * Exercises the REAL two-phase AI flow through the queue:
 * QueueController::addItemToQueue(action=requestAlt) →
 * OptimizeAiController::enqueueItem() → queue tick → AiController::
 * processMediaItem() → add-url.php (remote id + JWT) → next_action
 * retrieveAlt → get-url.php poll → HandleSuccess() → formatResultData()
 * (ucfirst + trailing period) → AiDataModel::handleNewData() (aipostmeta
 * row + _wp_attachment_image_alt + post excerpt/content/title).
 *
 * Credit-combination matrix: AI credits and
 * optimization credits are SEPARATE accounts. Verified here:
 *  - AI over-quota (add-url status 3) fails only the AI item; the global
 *    quotaExceeded flag stays off and optimization still runs.
 *  - Optimization over-quota (quotaExceeded=1) blocks the WHOLE
 *    processQueue() tick — INCLUDING pending AI work (pinned; open design
 *    question: hasQuota() is one boolean with no AI split).
 *  - optimize→AI and AI→optimize on the same item chain via next_action
 *    (QueueController::isItemInQueue IN_QUEUE_ACTION_ADDED) and both land
 *    — in single-pass AND multi-pass (thumbnails) optimizations, including
 *    when enqueue + processing share one PHP request (Queue::itemDone()
 *    invalidates the $isInQueue cache).
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Controller\AjaxController;
use ShortPixel\Controller\QueueController;
use ShortPixel\Model\AiDataModel;

class AiPipelineTest extends SPIO_IntegrationTestCase {

	public function set_up() {
		parent::set_up();

		$settings                 = \wpSPIO()->settings();
		$settings->ai_gen_alt     = 1;
		$settings->ai_gen_caption = 1;
		// Filename generation off: the rename path (Replacer2, file moves)
		// is out of scope for these tests.
		$settings->ai_gen_filename = 0;

		$this->purgeAiData();
	}

	public function tear_down() {
		$this->purgeAiData();
		parent::tear_down();
	}

	/** Drop aipostmeta rows and the AiDataModel in-memory model cache. */
	private function purgeAiData(): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
		// No SHOW TABLES guard — the table may be a session TEMPORARY table
		// (WP test framework rewrites dbDelta DDL), invisible to SHOW TABLES.
		$wpdb->query( "DELETE FROM `{$wpdb->prefix}shortpixel_aipostmeta`" );
		$wpdb->suppress_errors( $suppress );

		$ref  = new ReflectionClass( AiDataModel::class );
		$prop = $ref->getProperty( 'models' );
		$prop->setAccessible( true );
		$prop->setValue( null, array() );

		delete_transient( 'spio_ai_jwt_token' );
	}

	/** Upload a fixture and clear the auto-enqueued optimize item. */
	private function freshAttachment(): int {
		$attachment_id = $this->uploadFixture( 'fixture-small.jpg' );
		$this->purgeQueueTable();
		return $attachment_id;
	}

	/**
	 * Create a post whose content is stored exactly as given.
	 *
	 * A post saved by a user without `unfiltered_html` goes through kses,
	 * which rewrites the markup from WordPress 7.2 on (attributes reordered,
	 * the slash of void elements dropped). Tests that compare post_content
	 * byte for byte, or match the exact markup of an <img>, save the post as
	 * an administrator so the stored content is the content they wrote. The
	 * previous user is restored before the AI run.
	 */
	private function createPostWithExactContent( string $content ): int {
		$previous_user = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post_id = self::factory()->post->create( array( 'post_content' => $content ) );
		wp_set_current_user( $previous_user );

		// SENTINEL: the fixture is in the database as written.
		$this->assertSame( $content, get_post( $post_id )->post_content, 'Sentinel: the post content is stored unchanged.' );

		return $post_id;
	}

	private function enqueueAi( int $attachment_id ): object {
		$imageModel = \wpSPIO()->filesystem()->getImage( $attachment_id, 'media' );
		return ( new QueueController() )->addItemToQueue( $imageModel, array( 'action' => 'requestAlt' ) );
	}

	private function enqueueOptimize( int $attachment_id ): object {
		$imageModel = \wpSPIO()->filesystem()->getImage( $attachment_id, 'media' );
		return ( new QueueController() )->addItemToQueue( $imageModel );
	}

	private function freshImageModel( int $attachment_id ) {
		$this->resetPluginSingletons();
		return \wpSPIO()->filesystem()->getImage( $attachment_id, 'media' );
	}

	public function test_request_alt_roundtrip_stores_generated_data() {
		$attachment_id = $this->freshAttachment();

		$result = $this->enqueueAi( $attachment_id );
		$this->assertFalse( $result->is_error, 'AI enqueue must succeed: ' . print_r( $result->message, true ) );

		$this->runQueueUntilEmpty();

		// processTextResult(): ucfirst + trailing period on text fields.
		$this->assertSame(
			'A mock ai alt text.',
			get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'Generated alt must land in the WP alt meta, capitalised with a period'
		);

		$post = get_post( $attachment_id );
		$this->assertSame( 'A mock ai caption.', $post->post_excerpt, 'Caption must land in post_excerpt' );
		$this->assertSame( 'A mock ai description.', $post->post_content, 'Description must land in post_content' );
		$this->assertSame( 'a mock ai title', $post->post_title, 'post_title is written verbatim (no text formatting)' );

		// The aipostmeta record must exist and be marked generated.
		$aiModel = AiDataModel::getModelByAttachment( $attachment_id, 'media' );
		$this->assertSame( AiDataModel::AI_STATUS_GENERATED, $aiModel->getStatus(), 'aipostmeta row must be status GENERATED' );
		$generated = $aiModel->getGeneratedData();
		$this->assertSame( 'A mock ai alt text.', $generated['alt'] );
	}

	public function test_request_alt_sends_expected_payload_and_polls() {
		$attachment_id = $this->freshAttachment();
		$original_url  = wp_get_attachment_url( $attachment_id );

		$this->enqueueAi( $attachment_id );
		$this->runQueueUntilEmpty();

		$addRequests = array_values( array_filter( $this->api->requests, function ( $r ) {
			return false !== strpos( $r['url'], 'add-url.php' );
		} ) );
		$getRequests = array_values( array_filter( $this->api->requests, function ( $r ) {
			return false !== strpos( $r['url'], 'get-url.php' );
		} ) );

		$this->assertCount( 1, $addRequests, 'Exactly one add-url submission' );
		$this->assertGreaterThanOrEqual( 1, count( $getRequests ), 'At least one get-url poll' );

		$payload = $addRequests[0]['request'];
		$this->assertSame( $original_url, $payload['url'] );

		// 'filebase' is not in $textItems in formatResultData(), so the
		// original_filebase fallback is not sentence-formatted (ucfirst +
		// trailing dot) and replaceFiles() does not rename the real file when
		// the API returns no filebase.
		$this->assertSame(
			$original_url,
			wp_get_attachment_url( $attachment_id ),
			'An AI run without an API-generated filebase must leave the attachment URL untouched.'
		);
		$this->assertSame( '1', $payload['retry'] );
		$this->assertSame( 'v_2', $payload['version'] );
		$this->assertArrayHasKey( 'alt', $payload, 'ai_gen_alt=1 must put the alt job in the paramlist' );
		$this->assertArrayHasKey( 'caption', $payload );
		$this->assertArrayNotHasKey( 'file', $payload, 'ai_gen_filename=0 must keep the filename job out' );

		// The poll must reference the remote id issued by add-url (mock ids start at 5000).
		$this->assertGreaterThanOrEqual( 5000, (int) $getRequests[0]['request']['id'] );

		// The JWT from the response must be cached for the next request.
		$this->assertSame( 'mock-ai-jwt-token', get_transient( 'spio_ai_jwt_token' ) );
	}

	/**
	 * Regression: `prefer_keep_filename_if_relevant` must be sent INSIDE the
	 * `file` object of the AI payload — the API expects it there and ignores
	 * it at the payload root.
	 */
	public function test_filename_preference_flag_is_sent_inside_the_file_object() {
		$settings                             = \wpSPIO()->settings();
		$settings->ai_gen_filename            = 1;
		$settings->ai_filename_prefercurrent  = 1;

		$attachment_id = $this->freshAttachment();

		$this->enqueueAi( $attachment_id );
		$this->runQueueUntilEmpty();

		$addRequests = array_values( array_filter( $this->api->requests, function ( $r ) {
			return false !== strpos( $r['url'], 'add-url.php' );
		} ) );
		$this->assertNotEmpty( $addRequests, 'The AI job must reach add-url.php' );

		$payload = $addRequests[0]['request'];
		$this->assertArrayHasKey( 'file', $payload, 'ai_gen_filename=1 must put the filename job in the paramlist' );
		$this->assertArrayHasKey(
			'prefer_keep_filename_if_relevant',
			(array) $payload['file'],
			'The flag must live inside the file object, where the API reads it.'
		);
		$this->assertTrue( (bool) ( (array) $payload['file'] )['prefer_keep_filename_if_relevant'] );
		$this->assertArrayNotHasKey(
			'prefer_keep_filename_if_relevant',
			$payload,
			'The flag must no longer appear at the payload root.'
		);
	}

	public function test_processing_status_is_polled_until_ready() {
		$attachment_id = $this->freshAttachment();

		$this->api->aiWaitingRounds = 1;

		$this->enqueueAi( $attachment_id );
		$this->runQueueUntilEmpty( 40 );

		$this->assertSame(
			'A mock ai alt text.',
			get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'A status-1 (processing) round must be retried until the result arrives'
		);
	}

	/**
	 * MATRIX: missing AI credits + available optimization credits.
	 * The AI over-quota answer (status 3) must fail ONLY the AI item —
	 * never flip the global quotaExceeded flag — so optimization of the
	 * very same item still works.
	 */
	public function test_ai_over_quota_fails_item_but_optimization_still_runs() {
		$attachment_id = $this->freshAttachment();

		$this->api->aiAddStatus = 3; // AI_STATUS_OVERQUOTA

		$this->enqueueAi( $attachment_id );
		$this->runQueueUntilEmpty();

		$this->assertSame( '', (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ), 'No alt data on AI over-quota' );
		$this->assertEmpty( \wpSPIO()->settings()->quotaExceeded, 'AI over-quota must NOT set the global optimization quotaExceeded flag' );

		// Optimization credits are a separate account — same item must optimize.
		$this->api->aiAddStatus = null;
		$this->optimizeAttachment( $attachment_id );
		$this->assertTrue( $this->freshImageModel( $attachment_id )->isOptimized(), 'Optimization must succeed after an AI over-quota failure' );
	}

	/**
	 * MATRIX: missing optimization credits + available AI credits.
	 *
	 * PINNED (open design question): hasQuota() is a
	 * single boolean (settings->quotaExceeded) with no AI/optimization
	 * split, and processQueue() gates the WHOLE tick on it. So when
	 * optimization credits run out, queued AI work — paid from a separate
	 * credit account — is blocked too and answers NOQUOTA.
	 *
	 * @todo If AI is meant to keep working without optimization credits, the
	 *       quota gate needs an AI-aware split. This pins the CURRENT
	 *       behaviour; when the split lands, flip the expectations.
	 */
	public function test_optimization_over_quota_blocks_ai_processing_pinned() {
		$attachment_id = $this->freshAttachment();

		$this->enqueueAi( $attachment_id );
		$this->assertTrue( $this->queueHasWork(), 'Precondition: AI item queued' );

		\wpSPIO()->settings()->quotaExceeded = 1;

		$result = ( new QueueController() )->processQueue( array( 'media', 'custom' ) );

		$this->assertSame( AjaxController::NOQUOTA, $result->error, 'Optimization over-quota blocks the whole tick — flip when the AI-aware quota split lands' );
		$this->assertSame(
			'',
			(string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'AI work must not have been processed while the optimization quota gate is closed'
		);

		\wpSPIO()->settings()->quotaExceeded = 0;
	}

	/**
	 * MATRIX: optimization request followed by an AI request for the SAME
	 * item. The AI action must chain onto the queued item as a next_action
	 * and both results must land.
	 *
	 * Thumbnails off = single-pass optimization; the multi-pass (thumbnails
	 * on) variant is covered separately below.
	 */
	public function test_optimize_then_ai_on_same_item_completes_both() {
		\wpSPIO()->settings()->processThumbnails = 0;
		$attachment_id                           = $this->freshAttachment();

		$optResult = $this->enqueueOptimize( $attachment_id );
		$this->assertFalse( $optResult->is_error );

		$aiResult = $this->enqueueAi( $attachment_id );
		$this->assertFalse( $aiResult->is_error );
		$this->assertFalse( $aiResult->is_done, 'The AI action must be APPENDED to the queued optimize item (IN_QUEUE_ACTION_ADDED), not dropped' );

		$this->runQueueUntilEmpty( 40 );

		$this->assertTrue( $this->freshImageModel( $attachment_id )->isOptimized(), 'The optimization leg must complete' );
		$this->assertSame( 'A mock ai alt text.', get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ), 'The chained AI leg must complete too' );
	}

	/**
	 * MATRIX: the reverse order — AI request first, then an optimization
	 * request for the same item. Thumbnails off for the same single-pass
	 * reason as above.
	 */
	public function test_ai_then_optimize_on_same_item_completes_both() {
		\wpSPIO()->settings()->processThumbnails = 0;
		$attachment_id                           = $this->freshAttachment();

		$aiResult = $this->enqueueAi( $attachment_id );
		$this->assertFalse( $aiResult->is_error );

		$optResult = $this->enqueueOptimize( $attachment_id );
		$this->assertFalse( $optResult->is_error );
		$this->assertFalse( $optResult->is_done, 'The optimize action must be APPENDED to the queued AI item' );

		$this->runQueueUntilEmpty( 40 );

		$this->assertSame( 'A mock ai alt text.', get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ), 'The AI leg must complete' );
		$this->assertTrue( $this->freshImageModel( $attachment_id )->isOptimized(), 'The chained optimization leg must complete too' );
	}

	/**
	 * MATRIX: a MULTI-PASS optimization (thumbnails on — the default!) must
	 * still run the chained AI action. The "RESEND TO PROCESS MORE" branch
	 * (OptimizeController.php:379-398) re-enqueues a fresh QueueItem, but
	 * that item re-reads the queue row (which still carries next_actions)
	 * and newAction() preserves them across the data reset — verified here:
	 * the chain survives the resend.
	 */
	public function test_multipass_optimize_still_runs_chained_ai_action() {
		\wpSPIO()->settings()->processThumbnails = 1;
		$attachment_id                           = $this->freshAttachment();

		$optResult = $this->enqueueOptimize( $attachment_id );
		$this->assertFalse( $optResult->is_error );

		$aiResult = $this->enqueueAi( $attachment_id );
		$this->assertFalse( $aiResult->is_error );
		$this->assertFalse( $aiResult->is_done, 'Precondition: the AI action WAS appended to the queued item' );

		$this->runQueueUntilEmpty( 40 );

		$this->assertTrue( $this->freshImageModel( $attachment_id )->isOptimized(), 'The optimization leg completes' );

		$aiRequests = array_filter(
			$this->api->requests,
			function ( $r ) {
				return false !== strpos( $r['url'], 'add-url.php' );
			}
		);
		$this->assertNotCount( 0, $aiRequests, 'The chained AI request must reach the AI API despite the multi-pass resend' );
		$this->assertSame(
			'A mock ai alt text.',
			get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'The chained AI leg must complete after a multi-pass optimization'
		);
	}

	/**
	 * Queue::itemDone() invalidates the static Queue::$isInQueue cache entry
	 * (mirroring dropItem), so when enqueue, append and processing all happen
	 * inside ONE request (ajax "process now", WP-CLI, tests) the chained
	 * re-enqueue does not read a stale WAITING status and the chained action
	 * survives. The chaining tests above therefore need no
	 * flushQueueStatusCache() workaround.
	 */
	public function test_same_request_chain_survives_queue_cache() {
		\wpSPIO()->settings()->processThumbnails = 0;
		$attachment_id                           = $this->freshAttachment();

		$this->enqueueOptimize( $attachment_id );
		$aiResult = $this->enqueueAi( $attachment_id ); // populates the cache entry itemDone must clear
		$this->assertFalse( $aiResult->is_done, 'Precondition: the AI action WAS appended to the queued item' );

		// NO flushQueueStatusCache() here — that is the point.
		$this->runQueueUntilEmpty( 40 );

		$this->assertTrue( $this->freshImageModel( $attachment_id )->isOptimized(), 'The optimization leg completes' );
		$this->assertSame(
			'A mock ai alt text.',
			(string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'The chained AI action must complete within the same request.'
		);
	}

	/** A second AI request for an item with generated data must be refused (P_ALREADYDONE). */
	public function test_second_ai_request_is_refused() {
		$attachment_id = $this->freshAttachment();

		$this->enqueueAi( $attachment_id );
		$this->runQueueUntilEmpty();
		$this->assertSame( 'A mock ai alt text.', get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ), 'Precondition: first round generated' );

		AiDataModel::flushModelCache( $attachment_id );
		$result = $this->enqueueAi( $attachment_id );

		$this->assertTrue( $result->is_error, 'An item that already has AI data must not be re-queued' );
		$this->assertTrue( $result->is_done );
	}

	/**
	 * Manually updating the alt text after AI generation must reset the AI
	 * status so the item shows as "different" (user-edited) rather than
	 * clean-generated.
	 *
	 * Verified behaviour: AiDataModel::currentIsDifferent() returns true when
	 * the live _wp_attachment_image_alt deviates from the stored generated alt.
	 */
	public function test_updating_alt_text_after_ai_generation_resets_ai_status() {
		$attachment_id = $this->freshAttachment();

		$this->enqueueAi( $attachment_id );
		$this->runQueueUntilEmpty();

		$generated_alt = get_post_meta( $attachment_id, '_wp_attachment_image_alt', true );
		$this->assertSame( 'A mock ai alt text.', $generated_alt, 'Precondition: AI alt was generated' );

		// Simulate the user manually editing the alt text via WP (e.g. media
		// library edit screen). Update post meta directly as WP itself does.
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', 'My custom hand-typed alt' );

		// Re-load the model from DB so it reads fresh current data.
		AiDataModel::flushModelCache( $attachment_id );
		$aiModel = AiDataModel::getModelByAttachment( $attachment_id, 'media' );

		// The model must still report AI_STATUS_GENERATED (the record is not
		// wiped just because the user edited) — but currentIsDifferent() must
		// now return true because the live value diverges from the generated one.
		$this->assertSame(
			AiDataModel::AI_STATUS_GENERATED,
			$aiModel->getStatus(),
			'aipostmeta row must still be GENERATED after manual edit'
		);
		$this->assertTrue(
			$aiModel->currentIsDifferent(),
			'currentIsDifferent() must be true when the user overwrote the AI alt'
		);
	}

	/**
	 * Undoing AI data must restore the pre-AI alt text that was saved as the
	 * original value when AI first ran, remove the aipostmeta row, and leave
	 * the item processable again.
	 *
	 * Verified behaviour: AiDataModel::revert() writes original data back to
	 * WP, deletes the DB row, and flushes the model cache so isProcessable()
	 * returns true for a fresh model.
	 */
	public function test_undo_ai_data_restores_previous_alt_text() {
		$attachment_id = $this->freshAttachment();

		// Give the attachment a pre-existing alt before AI runs.
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', 'original human alt' );

		$this->enqueueAi( $attachment_id );
		$this->runQueueUntilEmpty();

		$this->assertSame(
			'A mock ai alt text.',
			get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'Precondition: AI must have overwritten the original alt'
		);

		// Undo via the model's revert() method — the same path OptimizeAiController
		// calls for the 'undoAltData' action (undoAltData()).
		AiDataModel::flushModelCache( $attachment_id );
		$aiModel = AiDataModel::getModelByAttachment( $attachment_id, 'media' );
		$aiModel->revert();

		// After revert the original alt must be back.
		$this->assertSame(
			'original human alt',
			get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'revert() must restore the pre-AI alt text'
		);

		// The aipostmeta row must be gone so the item is processable again.
		AiDataModel::flushModelCache( $attachment_id );
		$freshModel = AiDataModel::getModelByAttachment( $attachment_id, 'media' );
		$this->assertSame(
			AiDataModel::AI_STATUS_NOTHING,
			$freshModel->getStatus(),
			'Status must be AI_STATUS_NOTHING after revert'
		);
		$this->assertTrue(
			$freshModel->isProcessable(),
			'Item must be processable again after undo'
		);
	}

	/**
	 * Undo restores only the fields that still hold the generated text: a
	 * field the user edited after generation is user content and stays.
	 */
	public function test_undo_keeps_attachment_field_edited_after_generation() {
		$attachment_id = $this->freshAttachment();

		$this->enqueueAi( $attachment_id );
		$this->runQueueUntilEmpty();
		$this->assertSame( 'A mock ai caption.', get_post( $attachment_id )->post_excerpt, 'Precondition: AI caption was generated' );

		update_post_meta( $attachment_id, '_wp_attachment_image_alt', 'Alt the user wrote' );

		AiDataModel::flushModelCache( $attachment_id );
		AiDataModel::getModelByAttachment( $attachment_id, 'media' )->revert();

		$this->assertSame(
			'Alt the user wrote',
			get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'revert() must leave an alt the user edited after generation alone'
		);
		$this->assertSame( '', get_post( $attachment_id )->post_excerpt, 'revert() still restores the untouched caption' );
	}

	/**
	 * A requestAlt action submitted when no valid API key is configured must
	 * not reach the AI API; processQueue() must return APIKEY_FAILED and the
	 * alt text must remain empty.
	 *
	 * Verified behaviour: QueueController::processQueue() gates the whole tick
	 * on ApiKeyController::keyIsVerified(); with a missing/unverified key it
	 * returns AjaxController::APIKEY_FAILED without sending any HTTP request.
	 */
	public function test_ai_request_with_no_api_key_fails_with_no_key_error() {
		$attachment_id = $this->freshAttachment();

		// Remove the verified key so the system has no valid key at all.
		update_option(
			'spio_key',
			array(
				'apiKey'      => '',
				'verifiedKey' => false,
				'apiKeyTried' => '',
			)
		);
		// Reset singletons so ApiKeyController re-reads the option above.
		$this->resetPluginSingletons();

		// Without this, ApiKeyModel::checkRedirect() (ApiKeyModel.php:505) sees
		// an unverified key that never redirected and wp_safe_redirect()+exit()s,
		// killing the whole PHPUnit process mid-suite.
		\wpSPIO()->settings()->redirectedSettings = 1;

		$this->enqueueAi( $attachment_id );
		$this->assertTrue( $this->queueHasWork(), 'Precondition: AI item must be in the queue' );

		$result = ( new QueueController() )->processQueue( array( 'media', 'custom' ) );

		$this->assertSame(
			\ShortPixel\Controller\AjaxController::APIKEY_FAILED,
			$result->error,
			'processQueue() must return APIKEY_FAILED when no API key is set'
		);
		$this->assertSame(
			'',
			(string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'No alt must be written when the API key gate blocks the tick'
		);

		$aiRequests = array_filter( $this->api->requests, function ( $r ) {
			return false !== strpos( $r['url'], 'add-url.php' );
		} );
		$this->assertCount( 0, $aiRequests, 'No add-url.php request must be sent when key is missing' );
	}

	/**
	 * With aiPreserve=true, running AI on an item that already has alt text
	 * must not overwrite the existing alt (F_STATUS_PREVENTOVERRIDE), while
	 * fields that were empty are still filled.
	 *
	 * Verified behaviour: AiDataModel::getOptimizeData() excludes non-empty
	 * fields from the API paramlist when aiPreserve is on, and the API result
	 * for excluded fields carries the F_STATUS_PREVENTOVERRIDE integer status
	 * rather than a text string.
	 */
	public function test_preserve_existing_ai_data_setting_prevents_overwrite() {
		$attachment_id = $this->freshAttachment();

		// Pre-fill only alt — caption and description stay empty.
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', 'pre-existing human alt' );

		\wpSPIO()->settings()->aiPreserve      = 1;
		\wpSPIO()->settings()->ai_gen_alt      = 1;
		\wpSPIO()->settings()->ai_gen_caption  = 1;

		$this->enqueueAi( $attachment_id );
		$this->runQueueUntilEmpty();

		// The pre-existing alt must NOT have been replaced.
		$this->assertSame(
			'pre-existing human alt',
			get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'aiPreserve=true must protect a non-empty alt from AI overwrite'
		);

		// Caption (was empty) must have been filled.
		$post = get_post( $attachment_id );
		$this->assertNotEmpty(
			$post->post_excerpt,
			'aiPreserve=true must still fill empty caption'
		);

		// The AiDataModel record must reflect F_STATUS_PREVENTOVERRIDE for alt.
		AiDataModel::flushModelCache( $attachment_id );
		$aiModel    = AiDataModel::getModelByAttachment( $attachment_id, 'media' );
		$generated  = $aiModel->getGeneratedData();
		$this->assertSame(
			AiDataModel::F_STATUS_PREVENTOVERRIDE,
			$generated['alt'],
			'generated[alt] must be F_STATUS_PREVENTOVERRIDE when aiPreserve blocked the field'
		);
	}

	/**
	 * Without aiPreserve, running AI on an item that already has alt text
	 * must overwrite the existing alt with the AI-generated value.
	 *
	 * Verified behaviour: when aiPreserve is false, no fields are excluded
	 * from the API paramlist and AiDataModel::handleNewData() writes every
	 * generated value to WordPress.
	 */
	public function test_without_preserve_flag_ai_overwrites_existing_alt_text() {
		$attachment_id = $this->freshAttachment();

		update_post_meta( $attachment_id, '_wp_attachment_image_alt', 'pre-existing human alt' );

		\wpSPIO()->settings()->aiPreserve = 0;
		\wpSPIO()->settings()->ai_gen_alt = 1;

		$this->enqueueAi( $attachment_id );
		$this->runQueueUntilEmpty();

		$this->assertSame(
			'A mock ai alt text.',
			get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'Without aiPreserve the AI alt must overwrite the existing value'
		);
	}

	/**
	 * After undoing AI data, the item must be processable again, and a new
	 * AI generation pass (e.g. triggered by bulk) must succeed and write fresh
	 * generated values.
	 *
	 * Verified behaviour: revert() deletes the aipostmeta row, isProcessable()
	 * returns true, and a subsequent enqueue + queue run re-generates the data.
	 */
	public function test_undo_then_bulk_regenerates_ai_data() {
		$attachment_id = $this->freshAttachment();

		// First generation.
		$this->enqueueAi( $attachment_id );
		$this->runQueueUntilEmpty();
		$this->assertSame(
			'A mock ai alt text.',
			get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'Precondition: first generation must succeed'
		);

		// Undo.
		AiDataModel::flushModelCache( $attachment_id );
		$aiModel = AiDataModel::getModelByAttachment( $attachment_id, 'media' );
		$aiModel->revert();
		AiDataModel::flushModelCache( $attachment_id );

		// Verify item is processable after undo.
		$freshModel = AiDataModel::getModelByAttachment( $attachment_id, 'media' );
		$this->assertTrue( $freshModel->isProcessable(), 'Precondition: item must be processable after undo' );

		// Simulate "bulk regenerate" by re-enqueueing the item.
		// Reset mock request log so we can assert a new add-url call happens.
		$this->api->reset();
		$result = $this->enqueueAi( $attachment_id );
		$this->assertFalse( $result->is_error, 'Re-enqueue after undo must succeed: ' . print_r( $result->message ?? '', true ) );

		$this->runQueueUntilEmpty();

		$this->assertSame(
			'A mock ai alt text.',
			get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'Regeneration after undo must produce fresh AI alt text'
		);

		$addRequests = array_filter( $this->api->requests, function ( $r ) {
			return false !== strpos( $r['url'], 'add-url.php' );
		} );
		$this->assertGreaterThanOrEqual( 1, count( $addRequests ), 'A new add-url.php request must be sent during regeneration' );
	}

	/**
	 * Regression test: when SEVERAL images are AI-processed in the same PHP
	 * request, every image's in-content <img alt> must be updated in the
	 * post that embeds it — not just the first image's post.
	 *
	 * OptimizeAiController::replaceImageAttributes() creates a NEW Replacer2
	 * for every call, so the LIKE fragment from Setup::getSearchBase() always
	 * comes from this item's URL. Were the search base of an earlier item
	 * reused (a Replacer2 or Setup shared for the whole request), every AI
	 * item after the first would search post_content for the FIRST item's
	 * URL, handleReplace()'s filename filter would silently discard the found
	 * posts, and images 2..n would keep alt="" in content forever (the
	 * aipostmeta row makes isProcessable() false on re-runs).
	 *
	 * FLIP-alert: if this fails with only the first post updated, the search
	 * state is shared between items again.
	 */
	public function test_bulk_ai_updates_in_content_alt_for_every_image_not_just_the_first() {
		// Three attachments in one request — wp_unique_filename gives them
		// distinct file bases (fixture-small, fixture-small-1, fixture-small-2).
		$ids = array(
			$this->uploadFixture( 'fixture-small.jpg' ),
			$this->uploadFixture( 'fixture-small.jpg' ),
			$this->uploadFixture( 'fixture-small.jpg' ),
		);
		$this->purgeQueueTable();

		// Each image is embedded in its OWN post, with an empty alt.
		$posts = array();
		foreach ( $ids as $id ) {
			$img_tag      = '<img src="' . esc_url( wp_get_attachment_url( $id ) ) . '" alt="" />';
			$posts[ $id ] = self::factory()->post->create( array( 'post_content' => $img_tag ) );
		}

		foreach ( $ids as $id ) {
			$result = $this->enqueueAi( $id );
			$this->assertFalse( $result->is_error, 'AI enqueue must succeed for attachment ' . $id );
		}

		$this->runQueueUntilEmpty();

		foreach ( $ids as $id ) {
			$this->assertSame(
				'A mock ai alt text.',
				get_post_meta( $id, '_wp_attachment_image_alt', true ),
				"Attachment $id must get its WP alt meta (sanity — this part is independent of the in-content replacement)"
			);

			// Replacer's Updater writes post_content via direct SQL.
			clean_post_cache( $posts[ $id ] );
			$content = get_post( $posts[ $id ] )->post_content;
			$this->assertStringContainsString(
				'alt="A mock ai alt text."',
				$content,
				"Post embedding attachment $id must have its in-content alt filled. If only the first post got it, the replacer2 Setup singleton bug is back."
			);
		}
	}

	/**
	 * aiPreserve=true (default false): the in-content replacement
	 * (handleReplace) must only FILL empty alt attributes and leave
	 * human-written alts alone.
	 */
	public function test_aipreserve_only_fills_empty_in_content_alts() {
		$id         = $this->freshAttachment();
		$imageModel = $this->freshImageModel( $id );
		$src        = esc_url( wp_get_attachment_url( $id ) );

		// AFTER freshImageModel(): resetPluginSingletons() recreates the
		// SettingsModel, which would discard an unsaved in-memory value.
		\wpSPIO()->settings()->aiPreserve = 1;

		$post_human = self::factory()->post->create( array( 'post_content' => '<img src="' . $src . '" alt="human written alt" />' ) );
		$post_empty = self::factory()->post->create( array( 'post_content' => '<img src="' . $src . '" alt="" />' ) );

		$qItem   = \ShortPixel\Controller\Queue\QueueItems::getImageItem( $imageModel );
		$results = array(
			array( 'post_id' => $post_human, 'content' => get_post( $post_human )->post_content ),
			array( 'post_id' => $post_empty, 'content' => get_post( $post_empty )->post_content ),
		);
		$args    = array(
			'aiData' => array( 'alt' => 'A mock ai alt text.', 'caption' => 0 ),
			'qItem'  => $qItem,
			// handleReplace() reads args['prevAiData'].
			'prevAiData' => array(),
		);

		\ShortPixel\Controller\Optimizer\OptimizeAiController::getInstance()->handleReplace( $results, $args );

		// Replacer's Updater writes post_content via direct SQL.
		clean_post_cache( $post_human );
		clean_post_cache( $post_empty );

		$this->assertStringContainsString(
			'alt="human written alt"',
			get_post( $post_human )->post_content,
			'With aiPreserve on, an existing alt must NOT be overwritten.'
		);
		$this->assertStringContainsString(
			'alt="A mock ai alt text."',
			get_post( $post_empty )->post_content,
			'With aiPreserve on, an empty alt must still be filled.'
		);
	}

	/**
	 * ai_content_replace='none': replaceImageAttributes() must
	 * early-return, so a post whose content embeds the image goes BYTE-FOR-BYTE
	 * unchanged through the AI run. The Media Library alt meta must still be
	 * written (that path is independent of the content-replace toggle).
	 */
	public function test_ai_content_replace_none_leaves_post_content_untouched() {
		$id  = $this->freshAttachment();
		$src = esc_url( wp_get_attachment_url( $id ) );

		$original_content = '<p>Before</p><img src="' . $src . '" alt="editor wrote this" /><p>After</p>';
		$post_id          = $this->createPostWithExactContent( $original_content );

		// GOTCHA: any freshImageModel()/resetPluginSingletons() recreates
		// SettingsModel — flip the switch AFTER that would happen. Here we
		// have not called freshImageModel(), so this is safe.
		\wpSPIO()->settings()->ai_content_replace = 'none';

		$this->enqueueAi( $id );
		$this->runQueueUntilEmpty();

		// Media Library alt is written regardless of the content mode.
		$this->assertSame(
			'A mock ai alt text.',
			get_post_meta( $id, '_wp_attachment_image_alt', true ),
			"'none' still writes the Media Library alt meta"
		);

		clean_post_cache( $post_id );
		$this->assertSame(
			$original_content,
			get_post( $post_id )->post_content,
			"'none' mode must not touch post_content — byte-for-byte match required"
		);
	}

	/**
	 * ai_content_replace='overwrite': existing in-content alt IS
	 * replaced regardless of aiPreserve. This is the DOCUMENTED behavior of
	 * the overwrite mode — mirror of aiPreserve=off but explicit-opt-in.
	 */
	public function test_ai_content_replace_overwrite_replaces_existing_in_content_alt() {
		$id         = $this->freshAttachment();
		$imageModel = $this->freshImageModel( $id );
		$src        = esc_url( wp_get_attachment_url( $id ) );

		// AFTER freshImageModel(): resetPluginSingletons() recreated SettingsModel.
		\wpSPIO()->settings()->ai_content_replace = 'overwrite';
		\wpSPIO()->settings()->aiPreserve         = 1; // even with preserve on, overwrite wins

		$post_id = self::factory()->post->create(
			array( 'post_content' => '<img src="' . $src . '" alt="human written alt" />' )
		);

		$qItem = \ShortPixel\Controller\Queue\QueueItems::getImageItem( $imageModel );
		$args  = array(
			'aiData' => array( 'alt' => 'A mock ai alt text.', 'caption' => 0 ),
			'qItem'  => $qItem,
			// handleReplace() reads args['prevAiData'].
			'prevAiData' => array(),
		);

		\ShortPixel\Controller\Optimizer\OptimizeAiController::getInstance()->handleReplace(
			array( array( 'post_id' => $post_id, 'content' => get_post( $post_id )->post_content ) ),
			$args
		);

		clean_post_cache( $post_id );
		$this->assertStringContainsString(
			'alt="A mock ai alt text."',
			get_post( $post_id )->post_content,
			"'overwrite' must replace an existing in-content alt even with aiPreserve=1"
		);
	}

	/**
	 * Regression: the in-content filter anchors against the URL basename
	 * with a regex like `^photo(-\d+x\d+|-scaled)?\.jpg$`. A plain
	 * substring test on the URL would confuse `photo.jpg` with `my-photo.jpg`
	 * — running AI on `photo.jpg` would rewrite BOTH tags.
	 *
	 * Sets up a post embedding both filenames and asserts that only the
	 * photo.jpg <img> receives the AI alt; the my-photo.jpg <img> keeps its
	 * original alt.
	 */
	public function test_in_content_replace_does_not_leak_across_substring_filenames() {
		// Upload the "real" AI image as photo.jpg (or whatever wp_unique_filename gives us).
		$id_photo    = $this->uploadFixture( 'fixture-small.jpg' );
		$src_photo   = wp_get_attachment_url( $id_photo );
		$base_photo  = pathinfo( $src_photo, PATHINFO_FILENAME ); // e.g. fixture-small

		// Craft an intruder URL whose basename starts with "my-" + the real
		// base + ext. Its src doesn't need to point at an existing attachment;
		// handleReplace() only inspects the URL structure and post content.
		$intruder_src = str_replace(
			basename( $src_photo ),
			'my-' . basename( $src_photo ),
			$src_photo
		);

		$this->purgeQueueTable();

		$post_id = self::factory()->post->create(
			array(
				'post_content' =>
					'<img src="' . esc_url( $src_photo )    . '" alt="" />' .
					'<img src="' . esc_url( $intruder_src ) . '" alt="original intruder alt" />',
			)
		);

		$this->enqueueAi( $id_photo );
		$this->runQueueUntilEmpty();

		clean_post_cache( $post_id );
		$content = get_post( $post_id )->post_content;

		$this->assertStringContainsString(
			'alt="A mock ai alt text."',
			$content,
			'The real image (' . $base_photo . '.jpg) must receive its AI alt.'
		);
		$this->assertStringContainsString(
			'alt="original intruder alt"',
			$content,
			'my-' . $base_photo . '.jpg must NOT be swept up by the base-name filter.'
		);
	}

	/**
	 * Regression: FrontImage's rebuild loop preserves
	 * value-less attributes as bare booleans and passes src through esc_attr
	 * so `&amp;` in a URL survives. End-to-end check via the real replacement
	 * pipeline: after an AI run, the tag must carry both custom flags AND the
	 * escaped ampersand, AND the AI alt.
	 *
	 * Only data-* attributes are used here because WP's default kses img
	 * allowed-attrs list strips vendor tags like `nopin` on post insert (the
	 * FrontImage rebuild runs upstream of kses and matters on themes/plugins
	 * that bypass kses; here it is verified one-attribute-family-per-test).
	 */
	public function test_in_content_replace_preserves_bare_attrs_and_amp_entity() {
		$id  = $this->freshAttachment();
		$src = wp_get_attachment_url( $id );

		// Build a URL variant with an &amp; query string — the tag literal
		// includes bare-boolean data-* attrs (kses preserves data-*).
		$src_with_query = $src . '?w=100&amp;h=50';

		$post_id = self::factory()->post->create(
			array(
				'post_content' =>
					'<img src="' . $src_with_query . '" alt="" data-no-lazy data-nopin />',
			)
		);

		// Sanity: kses may still touch bare data-* — capture the actual
		// baseline so a rebuild-only regression is what we measure, not
		// kses-vs-not.
		$baseline = get_post( $post_id )->post_content;
		$this->assertMatchesRegularExpression(
			'/data-no-lazy/',
			$baseline,
			'Precondition: baseline post_content must contain the bare boolean attrs — otherwise this test cannot observe the FrontImage rebuild.'
		);

		$this->enqueueAi( $id );
		$this->runQueueUntilEmpty();

		clean_post_cache( $post_id );
		$content = get_post( $post_id )->post_content;

		$this->assertStringContainsString(
			'alt="A mock ai alt text."',
			$content,
			'Precondition: alt must have been updated by the AI pipeline (i.e. rebuild ran)'
		);
		$this->assertStringContainsString(
			'&amp;h=50',
			$content,
			'&amp; entity in src must survive the rebuild'
		);
		$this->assertMatchesRegularExpression(
			'/<img[^>]*\sdata-no-lazy(?![=\w-])/',
			$content,
			'Bare boolean attr data-no-lazy must survive rebuild'
		);
		$this->assertMatchesRegularExpression(
			'/<img[^>]*\sdata-nopin(?![=\w-])/',
			$content,
			'Bare boolean attr data-nopin must survive rebuild'
		);
	}

	/**
	 * Regression: when AI returns an INT status code for alt
	 * (e.g. F_STATUS_PREVENTOVERRIDE = a numeric int) and a text caption,
	 * handleReplace() must NOT trigger a tag rebuild for the post — the
	 * caption is not written into <img>, so a caption-only replacement would
	 * cause a lossy DOM parse+rebuild that changes byte content without any
	 * user-visible payload. Guard: caption branch runs only when $do_replace
	 * is already true (alt was replaced).
	 */
	public function test_caption_only_ai_data_does_not_rebuild_post_content() {
		$id         = $this->freshAttachment();
		$imageModel = $this->freshImageModel( $id );
		$src        = esc_url( wp_get_attachment_url( $id ) );

		// Reset settings AFTER freshImageModel() (which recreates SettingsModel).
		\wpSPIO()->settings()->ai_content_replace = 'missing';
		\wpSPIO()->settings()->aiPreserve         = 0;

		// Include a unique whitespace/attribute shape so we can detect a
		// rebuild-and-normalize. Capture what's actually stored (WP may
		// normalize on insert) as the byte-for-byte baseline.
		$post_id  = self::factory()->post->create(
			array(
				'post_content' =>
					'<div><img src="' . $src . '" alt="" data-baseline="marker-9" /></div>',
			)
		);
		$baseline = get_post( $post_id )->post_content;

		$qItem = \ShortPixel\Controller\Queue\QueueItems::getImageItem( $imageModel );
		$args  = array(
			// alt is an int (status), caption is a string.
			'aiData' => array( 'alt' => \ShortPixel\Model\AiDataModel::F_STATUS_PREVENTOVERRIDE, 'caption' => 'a caption' ),
			'qItem'  => $qItem,
			// handleReplace() reads args['prevAiData'].
			'prevAiData' => array(),
		);

		\ShortPixel\Controller\Optimizer\OptimizeAiController::getInstance()->handleReplace(
			array( array( 'post_id' => $post_id, 'content' => $baseline ) ),
			$args
		);

		clean_post_cache( $post_id );
		$this->assertSame(
			$baseline,
			get_post( $post_id )->post_content,
			'Caption-only AI data must NOT trigger a rebuild that alters post_content bytes ' .
			'(the caption branch must not invoke buildImage() and rewrite the tag).'
		);
		// Sentinel: prove our marker attribute is still there — if the tag
		// were dropped entirely (e.g. handleReplace bailed on the whole post)
		// this baseline-match would false-pass.
		$this->assertStringContainsString(
			'data-baseline="marker-9"',
			get_post( $post_id )->post_content,
			'Sentinel: the post still contains our img — the equality above is not vacuous'
		);
	}

	/**
	 * Regression: Updater::updatePost()
	 * uses wp_update_post() so hooks fire and revisions are created,
	 * then restores original post_modified via direct SQL + clean_post_cache.
	 * Assertions:
	 *   (a) a revision row exists for the post
	 *   (b) post_modified is UNCHANGED from before the AI run
	 *   (c) the save_post hook fired
	 */
	public function test_updater_fires_hooks_creates_revision_and_preserves_post_modified() {
		$id  = $this->freshAttachment();
		$src = esc_url( wp_get_attachment_url( $id ) );

		$post_id = self::factory()->post->create(
			array( 'post_content' => '<img src="' . $src . '" alt="" />' )
		);

		// Backdate post_modified to a distinct value so we can prove it's untouched.
		global $wpdb;
		$original_modified     = '2020-01-01 00:00:00';
		$original_modified_gmt = '2020-01-01 00:00:00';
		$wpdb->update(
			$wpdb->posts,
			array( 'post_modified' => $original_modified, 'post_modified_gmt' => $original_modified_gmt ),
			array( 'ID' => $post_id )
		);
		clean_post_cache( $post_id );

		// Baseline revision count (WP may or may not have any yet).
		$revisions_before = wp_get_post_revisions( $post_id );

		// Hook counter — count save_post fires for our post.
		$save_post_fires = 0;
		$counter         = function ( $post_id_hook ) use ( $post_id, &$save_post_fires ) {
			if ( (int) $post_id_hook === (int) $post_id ) {
				$save_post_fires++;
			}
		};
		add_action( 'save_post', $counter, 10, 1 );

		try {
			$this->enqueueAi( $id );
			$this->runQueueUntilEmpty();
		} finally {
			remove_action( 'save_post', $counter, 10 );
		}

		clean_post_cache( $post_id );
		$this->assertStringContainsString(
			'alt="A mock ai alt text."',
			get_post( $post_id )->post_content,
			'Precondition: the AI pipeline must have written the alt into post_content'
		);

		// (b) post_modified must survive the update.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT post_modified, post_modified_gmt FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
		$this->assertSame(
			$original_modified,
			$row->post_modified,
			'post_modified must remain unchanged after Updater::updatePost restores the raw timestamp'
		);
		$this->assertSame(
			$original_modified_gmt,
			$row->post_modified_gmt,
			'post_modified_gmt must remain unchanged after Updater::updatePost restores the raw timestamp'
		);

		// (a) at least one new revision row exists.
		$revisions_after = wp_get_post_revisions( $post_id );
		$this->assertGreaterThan(
			count( $revisions_before ),
			count( $revisions_after ),
			'wp_update_post() through Updater must produce a revision row'
		);

		// (c) save_post must have fired at least once for our post.
		$this->assertGreaterThanOrEqual(
			1,
			$save_post_fires,
			'save_post hook must fire when Updater uses wp_update_post'
		);
	}

	/**
	 * Regression: with defaults — ai_content_replace='missing' and
	 * aiPreserve=false — an editor-written in-content alt must not be
	 * overwritten. The 'missing' guard has no aiPreserve leg, so it always
	 * respects a non-empty alt, matching the UI label "Fill only where alt
	 * is missing (safe default)".
	 */
	public function test_missing_mode_preserves_existing_in_content_alt() {
		$id         = $this->freshAttachment();
		$imageModel = $this->freshImageModel( $id );
		$src        = esc_url( wp_get_attachment_url( $id ) );

		// AFTER freshImageModel(): SettingsModel was recreated.
		\wpSPIO()->settings()->ai_content_replace = 'missing';
		\wpSPIO()->settings()->aiPreserve         = 0;

		$post_id = self::factory()->post->create(
			array( 'post_content' => '<img src="' . $src . '" alt="editor wrote this" />' )
		);

		$qItem = \ShortPixel\Controller\Queue\QueueItems::getImageItem( $imageModel );
		$args  = array(
			'aiData' => array( 'alt' => 'A mock ai alt text.', 'caption' => 0 ),
			'qItem'  => $qItem,
			// handleReplace() reads args['prevAiData'].
			'prevAiData' => array(),
		);

		\ShortPixel\Controller\Optimizer\OptimizeAiController::getInstance()->handleReplace(
			array( array( 'post_id' => $post_id, 'content' => get_post( $post_id )->post_content ) ),
			$args
		);

		clean_post_cache( $post_id );
		$content = get_post( $post_id )->post_content;

		$this->assertStringContainsString(
			'alt="editor wrote this"',
			$content,
			'Missing-mode must preserve an existing editor-written in-content alt'
		);
		$this->assertStringNotContainsString(
			'alt="A mock ai alt text."',
			$content,
			'The AI alt must NOT be written over a non-empty in-content alt in missing mode'
		);
	}

	/**
	 * Contract for the replaced_content feedback channel:
	 * handleReplace() must record what it actually wrote into each post as
	 * $qItem->result()->replaced_content[$post_id] = ['alt' => string|false,
	 * 'caption' => string|false] — and must NOT record posts it preserved.
	 *
	 * NOTE the map is keyed by the CONTAINING POST's ID, not the attachment
	 * ID; the JS consumer (screen-media.js UpdateGutenBerg) indexes it by
	 * post id. If the server-side keying ever changes, this test documents
	 * the current contract and must be updated deliberately.
	 */
	public function test_handleReplace_records_replaced_content_per_rewritten_post_only() {
		$id         = $this->freshAttachment();
		$imageModel = $this->freshImageModel( $id );
		$src        = esc_url( wp_get_attachment_url( $id ) );

		\wpSPIO()->settings()->ai_content_replace = 'missing';
		\wpSPIO()->settings()->aiPreserve         = 0;

		$post_empty_alt = self::factory()->post->create(
			array( 'post_content' => '<img src="' . $src . '" alt="" />' )
		);
		$post_kept_alt  = self::factory()->post->create(
			array( 'post_content' => '<img src="' . $src . '" alt="editor wrote this" />' )
		);

		$qItem = \ShortPixel\Controller\Queue\QueueItems::getImageItem( $imageModel );
		$args  = array(
			'aiData' => array( 'alt' => 'A mock ai alt text.', 'caption' => 0 ),
			'qItem'  => $qItem,
			// handleReplace() reads args['prevAiData'].
			'prevAiData' => array(),
		);

		\ShortPixel\Controller\Optimizer\OptimizeAiController::getInstance()->handleReplace(
			array(
				array( 'post_id' => $post_empty_alt, 'content' => get_post( $post_empty_alt )->post_content ),
				array( 'post_id' => $post_kept_alt, 'content' => get_post( $post_kept_alt )->post_content ),
			),
			$args
		);

		$map = $qItem->result()->replaced_content;
		$this->assertIsArray( $map );

		$this->assertArrayHasKey(
			$post_empty_alt,
			$map,
			'replaced_content must gain an entry keyed by the CONTAINING POST id for a rewritten post'
		);
		$this->assertSame( 'A mock ai alt text.', $map[ $post_empty_alt ]['alt'] );
		$this->assertFalse( $map[ $post_empty_alt ]['caption'], 'No caption was generated (int status) — must stay false' );

		$this->assertArrayNotHasKey(
			$post_kept_alt,
			$map,
			'A post whose alt was preserved (missing mode) must NOT appear in replaced_content'
		);
		$this->assertArrayNotHasKey(
			$id,
			$map,
			'The map is keyed by post id, never by the attachment id'
		);
	}

	/**
	 * Regression: Updater::updatePost() wraps the content with wp_slash()
	 * before wp_update_post(), which unslashes again — passing UNSLASHED
	 * content would strip the backslashes that serialize_block_attributes()
	 * stores in Gutenberg block-attribute JSON (\u0022, \u002d\u002d etc.)
	 * and corrupt every image-block post on AI replacement.
	 */
	public function test_updatePost_preserves_backslashes_in_content() {
		$id  = $this->freshAttachment();
		$src = esc_url( wp_get_attachment_url( $id ) );

		// Build post content that mimics a Gutenberg image block: attribute
		// JSON with a backslash-escaped double quote (\u0022) in the block
		// comment. This is exactly the pattern serialize_block_attributes()
		// emits, and real posts store it with literal backslashes.
		$backslash_marker = 'foo \\u0022 bar'; // stored as: foo \u0022 bar
		$original_content =
			'<!-- wp:image {"caption":"' . $backslash_marker . '"} -->' .
			'<img src="' . $src . '" alt="" />' .
			'<!-- /wp:image -->';

		// wp_insert_post double-unslashes factory-injected content; go
		// straight to wpdb to make sure the literal backslash lands in DB.
		$post_id = self::factory()->post->create( array( 'post_content' => '' ) );
		global $wpdb;
		$wpdb->update(
			$wpdb->posts,
			array( 'post_content' => $original_content ),
			array( 'ID' => $post_id )
		);
		clean_post_cache( $post_id );
		$this->assertStringContainsString(
			$backslash_marker,
			get_post( $post_id )->post_content,
			'Precondition: the literal backslash must be present in post_content before AI runs'
		);

		$this->enqueueAi( $id );
		$this->runQueueUntilEmpty();

		clean_post_cache( $post_id );
		$after = get_post( $post_id )->post_content;

		// SENTINEL: prove the AI pipeline actually rewrote the post — a
		// "backslash preserved" claim would false-pass on an untouched post.
		$this->assertStringContainsString(
			'alt="A mock ai alt text."',
			$after,
			'Sentinel: the AI pipeline must have rewritten the <img> tag'
		);

		$this->assertStringContainsString(
			$backslash_marker,
			$after,
			'Block-attribute backslash escapes must survive Updater::updatePost (wp_slash fix)'
		);
	}

	/**
	 * Pins a known defect: replaceImageAttributes()
	 * early-returns when ai_content_replace='none', and undoAltData()
	 * routes through the SAME replaceImageAttributes() call — so a user who
	 * switches to 'none' AFTER generating AI data finds Undo silently no
	 * longer restores post content (though the Media Library alt IS reverted).
	 *
	 * FLIP-when-fixed: when the 'none' early-return is scoped away from
	 * undoAltData() (e.g. a separate reason parameter), flip the
	 * "assertStringContainsString('A mock ai alt text.')" to
	 * "assertStringNotContainsString(...)" and update the docstring.
	 */
	public function test_none_mode_silently_disables_undo_content_revert_pinned_for_deferred_fix() {
		$id  = $this->freshAttachment();
		$src = esc_url( wp_get_attachment_url( $id ) );

		// AiDataModel captures "original" from _wp_attachment_image_alt post
		// meta on first AI run — pre-populate it so revert() has something to
		// restore. The in-content alt starts EMPTY so default 'missing' mode
		// fills it (missing-mode never overwrites non-empty alts — see
		// test_missing_mode_preserves_existing_in_content_alt above).
		update_post_meta( $id, '_wp_attachment_image_alt', 'original human alt' );

		$post_id = self::factory()->post->create(
			array( 'post_content' => '<img src="' . $src . '" alt="" />' )
		);

		// Step 1: run AI under DEFAULT settings so the alt is written into content.
		$this->enqueueAi( $id );
		$this->runQueueUntilEmpty();

		clean_post_cache( $post_id );
		$this->assertStringContainsString(
			'alt="A mock ai alt text."',
			get_post( $post_id )->post_content,
			'Precondition: default settings must have rewritten in-content alt'
		);

		// Step 2: user switches ai_content_replace='none' after the fact.
		\wpSPIO()->settings()->ai_content_replace = 'none';

		// Step 3: trigger the undo path the same way AjaxController::undoAltData
		// does — it marks the slot with undoAltDataAction()
		// (action 'undoAltData') before calling the controller.
		$imageModel = $this->freshImageModel( $id );
		// freshImageModel() resets SettingsModel — re-apply after.
		\wpSPIO()->settings()->ai_content_replace = 'none';
		$qItem = \ShortPixel\Controller\Queue\QueueItems::getImageItem( $imageModel );
		$qItem->undoAltDataAction();
		\ShortPixel\Controller\Optimizer\OptimizeAiController::getInstance()->undoAltData( $qItem );

		// Media Library alt IS reverted (that path is not gated by 'none').
		$this->assertSame(
			'original human alt',
			get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'Sentinel: Media Library alt IS still reverted under none-mode undo'
		);

		clean_post_cache( $post_id );
		$content = get_post( $post_id )->post_content;

		// PIN: the AI alt survives in post content because 'none' short-circuited undo.
		$this->assertStringContainsString(
			'A mock ai alt text.',
			$content,
			'Pinned: switching to none-mode silently disables the undo content revert (bug). ' .
			'Flip to assertStringNotContainsString when undo is scoped away from the none early-return.'
		);
	}

	/**
	 * Regression: handleReplace() has a dedicated undo branch — when the
	 * queue item action is 'undoAltData', 'missing' mode restores the
	 * original alt where the current in-content alt EXACTLY matches the
	 * previously generated AI text (prevAiData): a manually edited alt
	 * counts as reviewed and is left alone. 'overwrite' mode restores
	 * unconditionally.
	 *
	 * NB: the BULK undo path reaches this branch too (covered in
	 * test-BulkOptimization.php). 'none' mode still blocks undo entirely
	 * (pinned above).
	 */
	public function test_undo_under_default_settings_restores_in_content_alt() {
		$id  = $this->freshAttachment();
		$src = esc_url( wp_get_attachment_url( $id ) );

		// AiDataModel captures "original" alt from the _wp_attachment_image_alt
		// post meta on first run. Pre-populate so revert() has something to
		// restore. In-content alt starts empty so 'missing' mode fills it.
		update_post_meta( $id, '_wp_attachment_image_alt', 'original human alt' );

		$post_id = self::factory()->post->create(
			array( 'post_content' => '<img src="' . $src . '" alt="" />' )
		);

		$this->enqueueAi( $id );
		$this->runQueueUntilEmpty();

		clean_post_cache( $post_id );
		$this->assertStringContainsString(
			'alt="A mock ai alt text."',
			get_post( $post_id )->post_content,
			'Precondition: the AI run filled the empty in-content alt'
		);

		$imageModel = $this->freshImageModel( $id );
		// Default settings: ai_content_replace stays at 'missing'.
		// Mirror AjaxController::undoAltData — it marks the
		// slot with undoAltDataAction() (action 'undoAltData') first.
		$qItem = \ShortPixel\Controller\Queue\QueueItems::getImageItem( $imageModel );
		$qItem->undoAltDataAction();
		\ShortPixel\Controller\Optimizer\OptimizeAiController::getInstance()->undoAltData( $qItem );

		// SENTINEL: the Media Library alt meta revert is NOT mode-gated and
		// proves undoAltData actually ran.
		$this->assertSame(
			'original human alt',
			get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'Sentinel: Media Library alt must revert under default-settings undo'
		);

		clean_post_cache( $post_id );
		$content = get_post( $post_id )->post_content;
		$this->assertStringNotContainsString(
			'alt="A mock ai alt text."',
			$content,
			'Default-mode undo must remove the AI alt from post content'
		);
		$this->assertStringContainsString(
			'alt="original human alt"',
			$content,
			'Default-mode undo restores the original in-content alt (exact-match rule)'
		);
	}

	/**
	 * Companion — the exact-match rule: if the user manually edited
	 * the in-content alt AFTER generation, 'missing'-mode undo must NOT touch
	 * it (a changed alt counts as reviewed). Only alts still exactly equal to
	 * the generated AI text are restored.
	 */
	public function test_undo_preserves_manually_edited_in_content_alt() {
		$id  = $this->freshAttachment();
		$src = esc_url( wp_get_attachment_url( $id ) );

		update_post_meta( $id, '_wp_attachment_image_alt', 'original human alt' );

		$post_id = self::factory()->post->create(
			array( 'post_content' => '<img src="' . $src . '" alt="" />' )
		);

		$this->enqueueAi( $id );
		$this->runQueueUntilEmpty();

		clean_post_cache( $post_id );
		$this->assertStringContainsString(
			'alt="A mock ai alt text."',
			get_post( $post_id )->post_content,
			'Precondition: the AI run filled the empty in-content alt'
		);

		// The user reviews and edits the alt in the post after generation.
		$edited = str_replace(
			'alt="A mock ai alt text."',
			'alt="my reviewed alt"',
			get_post( $post_id )->post_content
		);
		wp_update_post( array( 'ID' => $post_id, 'post_content' => $edited ) );

		$imageModel = $this->freshImageModel( $id );
		$qItem = \ShortPixel\Controller\Queue\QueueItems::getImageItem( $imageModel );
		$qItem->undoAltDataAction();
		\ShortPixel\Controller\Optimizer\OptimizeAiController::getInstance()->undoAltData( $qItem );

		// SENTINEL: meta revert proves undo ran.
		$this->assertSame(
			'original human alt',
			get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'Sentinel: Media Library alt must revert — undo ran'
		);

		clean_post_cache( $post_id );
		$this->assertStringContainsString(
			'alt="my reviewed alt"',
			get_post( $post_id )->post_content,
			'Exact-match rule: a manually edited in-content alt must survive the undo untouched'
		);
	}

	/**
	 * Regression: handleReplace() calls wp_check_post_lock($post_id) per
	 * CONTAINING POST (not the attachment id) inside the results loop, so a
	 * post under an active Gutenberg edit lock is skipped and not rewritten
	 * behind the editor's back.
	 *
	 * @todo wp_check_post_lock() returns false for the CURRENT user's own
	 *       lock, so a single admin with the editor open is still rewritten
	 *       under lock (not covered here). Suggested fix: check _edit_lock
	 *       freshness regardless of owner.
	 */
	public function test_replace_skips_posts_with_active_edit_lock() {
		$id  = $this->freshAttachment();
		$src = esc_url( wp_get_attachment_url( $id ) );

		// In-content alt starts EMPTY: default 'missing' mode
		// only fills empty alts, so without the lock this shape WOULD be
		// written — only the lock skip can keep it out.
		$post_id = self::factory()->post->create(
			array( 'post_content' => '<img src="' . $src . '" alt="" />' )
		);

		// Simulate an active Gutenberg editing session: create a real user
		// and write a FRESH _edit_lock meta in the same format wp_set_post_lock
		// uses ("<timestamp>:<user_id>"). Fresh timestamp = well under the
		// 150-second edit-lock window (wp_check_post_lock TTL), so
		// wp_check_post_lock($post_id) would return the user id if the SPIO
		// code ever consulted it.
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		update_post_meta( $post_id, '_edit_lock', time() . ':' . $user_id );

		// Confirm the lock is live from WP's own perspective.
		$this->assertNotFalse(
			wp_check_post_lock( $post_id ),
			'Precondition: wp_check_post_lock must report a live lock for the post before the AI run.'
		);

		// Run the full AI pipeline against this attachment — replaceImageAttributes
		// is invoked from HandleSuccess() under the queue tick.
		$this->enqueueAi( $id );
		$this->runQueueUntilEmpty();

		clean_post_cache( $post_id );
		$content = get_post( $post_id )->post_content;

		// SENTINEL: the pipeline really ran and generated — the Media Library
		// alt meta write is not lock-gated. Without this, the
		// assertion below could false-pass on a silently no-oping pipeline.
		$this->assertSame(
			'A mock ai alt text.',
			get_post_meta( $id, '_wp_attachment_image_alt', true ),
			'Sentinel: the AI pipeline must have run and written the Media Library alt meta.'
		);

		// The AI alt must NOT land in post_content while another
		// user's fresh edit lock is live — handleReplace skips locked posts.
		$this->assertStringNotContainsString(
			'alt="A mock ai alt text."',
			$content,
			'post_content must not be rewritten by AI while the post has an active _edit_lock.'
		);

		// Sentinel companion: the lock was still live throughout the run, so
		// the skip (not lock expiry) is what protected the post.
		$this->assertNotFalse(
			wp_check_post_lock( $post_id ),
			'Sentinel: the edit lock must still be live after the AI run.'
		);
	}

	/**
	 * When a generated field is disabled in settings, the stored AiDataModel
	 * generated payload holds an integer status for that field (F_STATUS_EXCLUDESETTING
	 * = -3). That integer is what OptimizeAiController::formatGenerated() then
	 * normalises and hands to the ajax response — see the payload-contract
	 * tests in tests/Controller/test-OptimizeAiController.php.
	 *
	 * Together with those unit tests this pins the end-to-end contract that
	 * "gen_caption off → generated['caption'] is int (never a string, never
	 * null)", so the client-side allowlist guard has something to filter.
	 */
	public function test_gen_caption_disabled_stores_integer_status_for_caption() {
		$id = $this->freshAttachment();

		// Alt on, caption OFF — the API will not be asked for caption, so
		// AiController::handleSuccess() will backfill F_STATUS_EXCLUDESETTING
		// from the returndatalist status.
		\wpSPIO()->settings()->ai_gen_alt     = 1;
		\wpSPIO()->settings()->ai_gen_caption = 0;

		$this->enqueueAi( $id );
		$this->runQueueUntilEmpty();

		AiDataModel::flushModelCache( $id );
		$aiModel   = AiDataModel::getModelByAttachment( $id, 'media' );
		$generated = $aiModel->getGeneratedData();

		$this->assertArrayHasKey( 'caption', $generated, 'A disabled-in-settings field must still occupy the generated key.' );
		$this->assertIsInt(
			$generated['caption'],
			'gen_caption=off must leave caption as an integer status (F_STATUS_EXCLUDESETTING) in the generated payload — '
			. 'the client-side allowlist in screen-media.js UpdateGutenBerg is the corruption guard.'
		);
	}

	/**
	 * Contrast case: aiPreserve has no effect on the alt branch — in 'missing' mode an existing
	 * in-content alt is preserved even with aiPreserve OFF. (aiPreserve
	 * still gates the caption-overwrite branch only.)
	 */
	public function test_missing_mode_preserves_existing_alt_even_with_aipreserve_off() {
		$id         = $this->freshAttachment();
		$imageModel = $this->freshImageModel( $id );
		$src        = esc_url( wp_get_attachment_url( $id ) );

		\wpSPIO()->settings()->aiPreserve = 0;

		$post_human = self::factory()->post->create( array( 'post_content' => '<img src="' . $src . '" alt="human written alt" />' ) );

		$qItem = \ShortPixel\Controller\Queue\QueueItems::getImageItem( $imageModel );
		$args  = array(
			'aiData' => array( 'alt' => 'A mock ai alt text.', 'caption' => 0 ),
			'qItem'  => $qItem,
			// handleReplace() reads args['prevAiData'].
			'prevAiData' => array(),
		);

		\ShortPixel\Controller\Optimizer\OptimizeAiController::getInstance()->handleReplace(
			array( array( 'post_id' => $post_human, 'content' => get_post( $post_human )->post_content ) ),
			$args
		);

		clean_post_cache( $post_human );
		$this->assertStringContainsString(
			'alt="human written alt"',
			get_post( $post_human )->post_content,
			'Missing mode must preserve the existing in-content alt even with aiPreserve off.'
		);
	}

	// -------------------------------------------------------------------
	// Known content-replace / undo defects (pinned)
	// -------------------------------------------------------------------

	/**
	 * Pins a known defect ("tall photos at Large size never get alt"):
	 * handleReplace() only matches in-content images whose basename fits
	 * `^<base>(-\d+x\d+|-scaled)?\.<ext>$`. When a size file name is taken,
	 * WordPress de-duplicates it with a trailing counter
	 * ("photo-768x1024-1.jpg" — typical for 3:4 portraits, whose
	 * Large and medium_large copies share 768x1024), so that <img> is skipped:
	 * it keeps an empty alt while the other sizes in the same post are filled.
	 * Affects Redo AI Replacement and the normal on-upload run alike.
	 *
	 * @todo Suggested fix: allow the counter in the pattern —
	 * `(-\d+x\d+(?:-\d+)?|-scaled)?`, or better, match against the file names
	 * actually listed in the attachment metadata.
	 * When fixed, this test fails; flip it: the de-duplicated size gets the AI alt too.
	 */
	public function test_pin_size_with_wp_dedupe_counter_is_skipped_by_content_replace_pinned_for_deferred_fix() {
		\wpSPIO()->settings()->ai_gen_caption     = 0;
		\wpSPIO()->settings()->ai_content_replace = 'missing';

		// The whole test runs as an administrator, like a run started from the
		// admin screens: the AI run saves the post again, and a save by a user
		// without `unfiltered_html` has kses rewrite the <img> markup (WordPress
		// 7.2 on), which the exact pattern below would no longer match.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$id   = $this->freshAttachment();
		$meta = wp_get_attachment_metadata( $id );
		$dir  = dirname( get_attached_file( $id ) );
		$u    = wp_upload_dir();

		// Recreate WordPress's de-duplicated sub-size name for 'large'.
		$large = $meta['sizes']['large']['file'];
		$dedup = preg_replace( '/(\.jpg)$/', '-1$1', $large );
		copy( $dir . '/' . $large, $dir . '/' . $dedup );
		$meta['sizes']['large']['file'] = $dedup;
		wp_update_attachment_metadata( $id, $meta );

		$dedup_url  = $u['url'] . '/' . $dedup;
		$normal_url = $u['url'] . '/' . $meta['sizes']['medium']['file'];
		$post_id    = $this->createPostWithExactContent(
			'<img src="' . esc_url( $dedup_url ) . '" alt="" /><img src="' . esc_url( $normal_url ) . '" alt="" />'
		);

		$this->enqueueAi( $id );
		$this->runQueueUntilEmpty();
		clean_post_cache( $post_id );
		$content = get_post( $post_id )->post_content;

		// SENTINEL: the run did write alt into this post (the normal size).
		$this->assertStringContainsString( 'alt="A mock ai alt text."', $content, 'Sentinel: the regular-size image in the same post was filled.' );

		// THE PIN: the de-duplicated size keeps its empty alt.
		$this->assertMatchesRegularExpression(
			'#<img src="' . preg_quote( esc_url( $dedup_url ), '#' ) . '" alt="" ?/?>#',
			$content,
			'Pinned: fixed? The "-WxH-1" size now gets the AI alt — flip this pin.'
		);
	}

	/**
	 * Markup the next two tests put in a post next to the image: everything
	 * here is legitimate content that kses removes for a user without the
	 * `unfiltered_html` capability.
	 */
	private function contentKsesWouldStrip( string $src ): string {
		return '<p>Intro</p><img src="' . $src . '" srcset="' . $src . ' 1x" alt="" />'
			. '<iframe src="https://www.youtube.com/embed/abc" width="560" height="315"></iframe>'
			. '<form action="/subscribe" method="post"><input type="email" name="email"><button>Go</button></form>'
			. '<p>Outro</p>';
	}

	/**
	 * An AI run without the `unfiltered_html` capability changes the alt and
	 * nothing else in the post.
	 *
	 * handleReplace() saves the post through Replacer2's Updater::updatePost()
	 * with `bypass_kses`, so the save does not run the post content through
	 * kses. Without it, a run with no user (background processing through
	 * cron, WP-CLI without --user), any role below super admin on multisite
	 * and any user on a site with DISALLOW_UNFILTERED_HTML would strip the
	 * iframes, forms and inputs, scripts, inline SVG, <picture>/<source> and
	 * srcset / sizes of every post it writes an alt into. The kses filters are
	 * back in place for the rest of the request.
	 */
	public function test_ai_run_without_unfiltered_html_keeps_other_content_of_the_post() {
		\wpSPIO()->settings()->ai_gen_caption     = 0;
		\wpSPIO()->settings()->ai_content_replace = 'missing';

		$id      = $this->freshAttachment();
		$content = $this->contentKsesWouldStrip( esc_url( wp_get_attachment_url( $id ) ) );
		// SENTINEL (inside the helper): the post is stored exactly as written.
		$post_id = $this->createPostWithExactContent( $content );

		// The run has no user, like background processing through cron.
		wp_set_current_user( 0 );
		// SENTINEL: the run has no unfiltered_html capability, so kses is active.
		$this->assertFalse( current_user_can( 'unfiltered_html' ), 'Sentinel: the run has no unfiltered_html capability.' );
		$this->assertSame( 10, has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'Sentinel: the kses filters are active before the run.' );

		$this->enqueueAi( $id );
		$this->runQueueUntilEmpty();
		clean_post_cache( $post_id );
		$after = get_post( $post_id )->post_content;

		// SENTINEL: the run did save this post.
		$this->assertStringContainsString( 'alt="A mock ai alt text."', $after, 'Sentinel: the AI alt was written into the post.' );

		$this->assertStringContainsString( '<p>Intro</p>', $after );
		$this->assertStringContainsString( '<iframe src="https://www.youtube.com/embed/abc" width="560" height="315"></iframe>', $after );
		$this->assertStringContainsString( '<form action="/subscribe" method="post"><input type="email" name="email"><button>Go</button></form>', $after );
		$this->assertStringContainsString( 'srcset=', $after );
		$this->assertStringContainsString( '<p>Outro</p>', $after );
		$this->assertSame( 10, has_filter( 'content_save_pre', 'wp_filter_post_kses' ), 'The kses filters are back after the run.' );
	}

	/**
	 * Pins a known defect: writing an AI alt into a post can add an
	 * attribute to the image tag that the author did not write, and saves
	 * it. handleReplace() replaces the tag with one rebuilt from the parsed
	 * attributes (FrontImage::buildImage()), and the parser (libxml2 before
	 * 2.14) reads an attribute name of more than 100 characters as two
	 * attributes. The save skips kses, so nothing filters the new attribute.
	 * Here the remainder of the long name is `title`; the author of the tag
	 * chooses it.
	 *
	 * @todo In OptimizeAiController::handleReplace(): change only the alt
	 *       (and caption) in the original tag, for instance with
	 *       WP_HTML_Tag_Processor, instead of saving a rebuilt tag.
	 * When fixed, this test fails; flip it: the saved tag has the AI alt,
	 * still carries the long attribute with its value, and has no `title`.
	 */
	public function test_ai_alt_replace_saves_an_attribute_the_tag_did_not_have_pinned_for_deferred_fix() {
		if ( LIBXML_VERSION >= 21400 ) {
			$this->markTestSkipped( 'libxml2 2.14 and later read a long attribute name in one piece.' );
		}

		\wpSPIO()->settings()->ai_gen_caption     = 0;
		\wpSPIO()->settings()->ai_content_replace = 'missing';

		$id      = $this->freshAttachment();
		$long    = 'data-' . str_repeat( 'a', 95 ) . 'title';
		$content = '<p>Intro</p><img src="' . esc_url( wp_get_attachment_url( $id ) ) . '" ' . $long . '="hello" alt="" /><p>Outro</p>';
		// SENTINEL (inside the helper): the post is stored exactly as written.
		$post_id = $this->createPostWithExactContent( $content );
		$this->assertDoesNotMatchRegularExpression( '/\stitle=/', $content, 'Sentinel: the stored tag has no title attribute.' );

		$this->enqueueAi( $id );
		$this->runQueueUntilEmpty();
		clean_post_cache( $post_id );
		$after = get_post( $post_id )->post_content;

		// SENTINELS: the run saved this post, and left the text around the image alone.
		$this->assertStringContainsString( 'alt="A mock ai alt text."', $after, 'Sentinel: the AI alt was written into the post.' );
		$this->assertStringContainsString( '<p>Intro</p>', $after );
		$this->assertStringContainsString( '<p>Outro</p>', $after );

		// THE PIN: the saved tag has a title attribute, and the long attribute lost its value.
		$this->assertMatchesRegularExpression( '/\stitle="hello"/', $after, 'Pinned: fixed? The saved tag has no attribute the author did not write — flip this pin.' );
		$this->assertStringNotContainsString( $long . '="hello"', $after, 'Pinned: fixed? The long attribute keeps its name and value — flip this pin.' );
	}

	/**
	 * The same run started by an administrator (who has `unfiltered_html`)
	 * changes the alt and nothing else: iframe, form and srcset stay. Shows
	 * that the result does not depend on the user the run happens to have.
	 */
	public function test_ai_run_as_administrator_keeps_other_content_of_the_post() {
		\wpSPIO()->settings()->ai_gen_caption     = 0;
		\wpSPIO()->settings()->ai_content_replace = 'missing';

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( current_user_can( 'unfiltered_html' ), 'Sentinel: the run has the unfiltered_html capability.' );

		$id      = $this->freshAttachment();
		$content = $this->contentKsesWouldStrip( esc_url( wp_get_attachment_url( $id ) ) );
		$post_id = $this->createPostWithExactContent( $content );

		$this->enqueueAi( $id );
		$this->runQueueUntilEmpty();
		clean_post_cache( $post_id );
		$after = get_post( $post_id )->post_content;

		// SENTINEL: the run did save this post.
		$this->assertStringContainsString( 'alt="A mock ai alt text."', $after, 'Sentinel: the AI alt was written into the post.' );

		$this->assertStringContainsString( '<iframe src="https://www.youtube.com/embed/abc" width="560" height="315"></iframe>', $after );
		$this->assertStringContainsString( '<form action="/subscribe" method="post"><input type="email" name="email"><button>Go</button></form>', $after );
		$this->assertStringContainsString( 'srcset=', $after );
	}

	/**
	 * Pins a known defect ("Undo can't bring back my own alt after
	 * Overwrite"): in 'overwrite' mode the AI replaces an alt the user wrote
	 * in the post, but that in-post text is never stored anywhere: undo only
	 * knows the Media Library's ORIGINAL alt (empty here), and 'overwrite'
	 * undo writes that back unconditionally, so the user's text becomes "".
	 * No warning is shown before choosing Overwrite.
	 *
	 * @todo Suggested fix: store the replaced in-post alt per post (e.g. next to
	 * replaced_content) and restore THAT on undo; at minimum, warn in the
	 * Overwrite option that post alts cannot be restored.
	 * When fixed, this test fails; flip it: the user's own alt comes back after undo.
	 */
	public function test_pin_undo_after_overwrite_loses_the_users_own_in_post_alt_pinned_for_deferred_fix() {
		\wpSPIO()->settings()->ai_content_replace = 'overwrite';
		\wpSPIO()->settings()->aiPreserve         = 0;

		$id  = $this->freshAttachment();
		$src = esc_url( wp_get_attachment_url( $id ) );
		$this->assertSame( '', (string) get_post_meta( $id, '_wp_attachment_image_alt', true ), 'Sentinel: the Media Library alt starts empty.' );

		$post_id = self::factory()->post->create(
			array( 'post_content' => '<img src="' . $src . '" alt="my own alt" />' )
		);

		$this->enqueueAi( $id );
		$this->runQueueUntilEmpty();
		clean_post_cache( $post_id );
		$this->assertStringContainsString( 'alt="A mock ai alt text."', get_post( $post_id )->post_content, 'Precondition: Overwrite replaced the user\'s alt (as the label says).' );

		$qItem = \ShortPixel\Controller\Queue\QueueItems::getImageItem( $this->freshImageModel( $id ) );
		$qItem->undoAltDataAction();
		\ShortPixel\Controller\Optimizer\OptimizeAiController::getInstance()->undoAltData( $qItem );

		clean_post_cache( $post_id );
		$content = get_post( $post_id )->post_content;
		// SENTINEL: undo ran and did rewrite the post (the AI alt is gone).
		$this->assertStringNotContainsString( 'A mock ai alt text.', $content, 'Sentinel: undo removed the AI alt from the post.' );

		// THE PIN: the user's own text is not restored — the alt is empty.
		$this->assertStringNotContainsString( 'my own alt', $content, 'Pinned: fixed? The user\'s own alt is restored — flip this pin.' );
		$this->assertMatchesRegularExpression( '#alt=""#', $content, 'Pinned: the alt was emptied.' );
	}

	/**
	 * Pins a known defect ("AI caption shows in the editor but not in
	 * the saved post"): handleReplace() records the generated caption in
	 * replaced_content (so the open Gutenberg editor shows it via
	 * UpdateGutenBerg), but FrontImage::$caption is only a placeholder:
	 * buildImage() never writes a caption into post_content. The saved post
	 * therefore has no caption until the user saves from the editor.
	 *
	 * @todo Suggested fix: pick one behaviour — either stop reporting the caption
	 * in replaced_content (editor and post both without it), or really write
	 * it (Gutenberg: the image block's <figcaption>).
	 * When fixed, this test fails; flip it: replaced_content caption and post_content agree.
	 */
	public function test_pin_caption_reported_to_editor_but_never_written_to_post_pinned_for_deferred_fix() {
		\wpSPIO()->settings()->ai_content_replace = 'missing';
		\wpSPIO()->settings()->aiPreserve         = 0;

		$id         = $this->freshAttachment();
		$imageModel = $this->freshImageModel( $id );
		$src        = esc_url( wp_get_attachment_url( $id ) );
		$post_id    = self::factory()->post->create(
			array( 'post_content' => '<!-- wp:image {"id":' . $id . '} --><figure class="wp-block-image"><img src="' . $src . '" alt="" class="wp-image-' . $id . '"/></figure><!-- /wp:image -->' )
		);

		$qItem = \ShortPixel\Controller\Queue\QueueItems::getImageItem( $imageModel );
		\ShortPixel\Controller\Optimizer\OptimizeAiController::getInstance()->handleReplace(
			array( array( 'post_id' => $post_id, 'content' => get_post( $post_id )->post_content ) ),
			array(
				'aiData'     => array( 'alt' => 'A mock ai alt text.', 'caption' => 'A mock ai caption.' ),
				'qItem'      => $qItem,
				'prevAiData' => array(),
			)
		);

		$map = $qItem->result()->replaced_content;
		clean_post_cache( $post_id );
		$content = get_post( $post_id )->post_content;

		// SENTINELS: the alt went into the post, and the editor is told about a caption.
		$this->assertStringContainsString( 'alt="A mock ai alt text."', $content, 'Sentinel: the alt was written into the post.' );
		$this->assertSame( 'A mock ai caption.', $map[ $post_id ]['caption'] ?? null, 'Sentinel: replaced_content reports the caption to the editor.' );

		// THE PIN: the saved post has no caption.
		$this->assertStringNotContainsString( 'A mock ai caption.', $content, 'Pinned: fixed? The caption is now in the saved post (or no longer reported) — flip this pin.' );
	}

	/**
	 * Regression: the "is this image already used?" check must run on AI
	 * renames that are not fresh uploads.
	 *
	 * replaceFiles() skips the rename of an image that published content
	 * already uses unless recent_upload is true. A missing flag means
	 * "check" (`true !==`), and the flag is carried through requestAlt →
	 * retrieveAlt, so bulk / Media Library AI runs do not rename images used
	 * in published posts.
	 */
	public function test_ai_rename_keeps_the_name_of_an_image_used_in_a_published_post() {
		\wpSPIO()->settings()->ai_gen_filename    = 1;
		\wpSPIO()->settings()->ai_content_replace = 'missing';
		$this->api->aiFields['generated_file_name'] = 'used-ai-name-' . strtolower( wp_generate_password( 4, false, false ) );

		$id       = $this->freshAttachment();
		$old_file = get_attached_file( $id );
		$post_id  = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => '<img src="' . esc_url( wp_get_attachment_url( $id ) ) . '" alt="" />',
			)
		);
		// SENTINEL: the image really is used in published content (what the check looks for).
		$this->assertStringContainsString( basename( $old_file ), get_post( $post_id )->post_content );

		// A non-upload AI run (bulk / media library): no recent_upload flag.
		$this->enqueueAi( $id );
		$this->runQueueUntilEmpty();

		clean_post_cache( $id );
		$new_file = get_attached_file( $id );

		// SENTINEL: the AI run itself completed (the alt was generated).
		$this->assertNotEmpty( get_post_meta( $id, '_wp_attachment_image_alt', true ), 'Sentinel: the AI run completed and wrote the alt.' );

		$this->assertSame( basename( $old_file ), basename( $new_file ), 'An image used in a published post keeps its name.' );
		$this->assertFileExists( $old_file, 'The file was not moved.' );
	}

	/**
	 * Counterpart — the usage check must not block renames in general: an image
	 * that no published content uses is still renamed by a non-upload AI run.
	 */
	public function test_ai_rename_still_renames_an_unused_image() {
		\wpSPIO()->settings()->ai_gen_filename    = 1;
		$this->api->aiFields['generated_file_name'] = 'unused-ai-name-' . strtolower( wp_generate_password( 4, false, false ) );

		$id       = $this->freshAttachment();
		$old_file = get_attached_file( $id );

		$this->enqueueAi( $id );
		$this->runQueueUntilEmpty();

		clean_post_cache( $id );
		$this->assertStringContainsString( $this->api->aiFields['generated_file_name'], basename( get_attached_file( $id ) ), 'An unused image is renamed by AI.' );
		$this->assertFileDoesNotExist( $old_file, 'The old file was moved.' );
	}

	/**
	 * Counterpart — a fresh upload (recent_upload=true) skips the usage
	 * check: the flag must survive requestAlt → retrieveAlt, so an image that
	 * is already used in a published post is still renamed when it was just
	 * uploaded. With the `true !==` guard a lost flag would block this rename.
	 */
	public function test_recent_upload_flag_survives_the_ai_queue_and_skips_the_usage_check() {
		\wpSPIO()->settings()->ai_gen_filename    = 1;
		$this->api->aiFields['generated_file_name'] = 'recent-ai-name-' . strtolower( wp_generate_password( 4, false, false ) );

		$id       = $this->freshAttachment();
		$old_file = get_attached_file( $id );
		self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => '<img src="' . esc_url( wp_get_attachment_url( $id ) ) . '" alt="" />',
			)
		);

		$imageModel = \wpSPIO()->filesystem()->getImage( $id, 'media' );
		( new QueueController() )->addItemToQueue( $imageModel, array( 'action' => 'requestAlt', 'recent_upload' => true ) );
		$this->runQueueUntilEmpty();

		clean_post_cache( $id );
		$this->assertStringContainsString( $this->api->aiFields['generated_file_name'], basename( get_attached_file( $id ) ), 'A recent upload is renamed even when already used.' );
		$this->assertFileDoesNotExist( $old_file, 'The old file was moved.' );
	}

	// -------------------------------------------------------------------
	// Upload flag when only AI runs on upload (auto-optimize off)
	// -------------------------------------------------------------------

	/** Copy of every registered hook, so a test can re-run initHooks() and put things back. */
	private function snapshotHooks(): array {
		$saved = array();
		foreach ( $GLOBALS['wp_filter'] as $name => $hook ) {
			$saved[ $name ] = clone $hook;
		}
		return $saved;
	}

	private function restoreHooks( array $saved ): void {
		$GLOBALS['wp_filter'] = $saved;
	}

	private function resetRecentUploads(): void {
		$p = ( new ReflectionClass( \ShortPixel\Controller\AdminController::class ) )->getProperty( 'recentUploads' );
		$p->setAccessible( true );
		$p->setValue( null, array() );
	}

	/**
	 * With "optimize on upload" OFF but "AI on upload" ON, the plugin must
	 * still register the add_attachment hook: it is what marks an attachment
	 * as a recent upload. Registered only inside the auto-optimize branch,
	 * AI-only sites would never flag their uploads and every AI rename of a
	 * new upload would go through the usage check.
	 */
	public function test_ai_only_upload_setup_registers_the_add_attachment_hook() {
		$settings                   = \wpSPIO()->settings();
		$settings->autoMediaLibrary = 0;
		$settings->enable_ai        = 1;
		$settings->autoAI           = 1;
		\wpSPIO()->env()->is_autoprocess = false;

		$admin = \ShortPixel\Controller\AdminController::getInstance();
		$saved = $this->snapshotHooks();
		try {
			remove_all_actions( 'add_attachment' );
			remove_all_filters( 'wp_generate_attachment_metadata' );

			\wpSPIO()->initHooks();

			// SENTINELS: auto-optimize really is off, auto-AI really is on.
			$this->assertFalse( has_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleImageUploadHook' ) ), 'Sentinel: the optimize-on-upload hook is not registered.' );
			$this->assertNotFalse( has_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleAiImageUploadHook' ) ), 'Sentinel: the AI-on-upload hook is registered.' );

			$this->assertNotFalse(
				has_action( 'add_attachment', array( $admin, 'addAttachmentHook' ) ),
				'With only AI on upload enabled, add_attachment must be hooked so new uploads are flagged as recent.'
			);
		} finally {
			$this->restoreHooks( $saved );
			\wpSPIO()->env()->is_autoprocess = true;
		}
	}

	/**
	 * End to end, AI-only upload: the upload is flagged as recent, the flag
	 * survives the AI queue, and the new file is renamed even though a
	 * published post already uses the image by the time the AI answers
	 * (e.g. the image was inserted into a post straight after uploading).
	 * Without the flag the usage check would find that post and keep the old
	 * name.
	 */
	public function test_ai_only_upload_is_renamed_although_a_post_uses_it_before_the_ai_answers() {
		$settings                   = \wpSPIO()->settings();
		$settings->autoMediaLibrary = 0;
		$settings->enable_ai        = 1;
		$settings->autoAI           = 1;
		$settings->ai_gen_filename  = 1;
		$this->api->aiFields['generated_file_name'] = 'ai-only-upload-' . strtolower( wp_generate_password( 4, false, false ) );

		$admin = \ShortPixel\Controller\AdminController::getInstance();
		$saved = $this->snapshotHooks();
		try {
			// The hooks an AI-only site registers at boot (see the test above).
			remove_all_actions( 'add_attachment' );
			remove_all_filters( 'wp_generate_attachment_metadata' );
			add_action( 'add_attachment', array( $admin, 'addAttachmentHook' ) );
			add_filter( 'wp_generate_attachment_metadata', array( $admin, 'handleAiImageUploadHook' ), 4, 2 );
			$this->resetRecentUploads();

			$id       = $this->uploadFixture( 'fixture-small.jpg' );
			$old_file = get_attached_file( $id );
		} finally {
			$this->restoreHooks( $saved );
		}

		// SENTINEL: the upload queued the AI job itself (nothing else did).
		$this->assertTrue( $this->queueHasWork(), 'Sentinel: the AI-on-upload hook queued the item.' );

		self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => '<img src="' . esc_url( wp_get_attachment_url( $id ) ) . '" alt="" />',
			)
		);

		$this->runQueueUntilEmpty();

		clean_post_cache( $id );
		$this->assertStringContainsString( $this->api->aiFields['generated_file_name'], basename( get_attached_file( $id ) ), 'A new upload is renamed by AI even when a post already uses it.' );
		$this->assertFileDoesNotExist( $old_file, 'The old file was moved.' );
	}
}
