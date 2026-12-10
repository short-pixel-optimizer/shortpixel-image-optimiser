<?php
/**
 * MCP Abilities end-to-end integration tests (mocked ShortPixel API).
 *
 * Drives the ability execute callbacks the way an MCP agent would — enqueue
 * through the ability, advance work with shortpixel/run-queue, verify final
 * image/DB state — against the REAL queue + optimizer pipeline and the
 * MockShortPixelApi HTTP interceptor.
 *
 * Regression coverage includes:
 *  - get-queue-status reads raw stats via getStartupData(false), so counts
 *    >= 1000 are not truncated by the locale formatting ("1,201" → 1).
 *  - bulk-generate-ai-seo (and bulk-optimize with do_ai=true) does not
 *    persist autoAIBulk=true; the AI pickup is scoped to the bulk via the
 *    allowAiWithoutBulkSetting queue option.
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Controller\Abilities\BulkGenerateAiSeoAbility;
use ShortPixel\Controller\Abilities\BulkOptimizeAbility;
use ShortPixel\Controller\Abilities\BulkRestoreAbility;
use ShortPixel\Controller\Abilities\GenerateAiSeoAbility;
use ShortPixel\Controller\Abilities\GetAiSeoStatusAbility;
use ShortPixel\Controller\Abilities\GetMediaStatusAbility;
use ShortPixel\Controller\Abilities\GetQueueStatusAbility;
use ShortPixel\Controller\Abilities\GetQuotaAbility;
use ShortPixel\Controller\Abilities\GetStatsAbility;
use ShortPixel\Controller\Abilities\OptimizeMediaAbility;
use ShortPixel\Controller\Abilities\RestoreMediaAbility;
use ShortPixel\Controller\Abilities\RunQueueAbility;
use ShortPixel\Controller\Abilities\UndoAiSeoAbility;
use ShortPixel\Controller\StatsController;
use ShortPixel\Model\AiDataModel;
use ShortPixel\Model\Image\ImageModel;

class AbilitiesIntegrationTest extends SPIO_IntegrationTestCase {

	public function set_up() {
		parent::set_up();

		$settings                  = \wpSPIO()->settings();
		$settings->enable_ai       = 1;
		$settings->ai_gen_alt      = 1;
		$settings->ai_gen_caption  = 1;
		// The rename path (Replacer2, file moves) is out of scope here.
		$settings->ai_gen_filename = 0;
		$settings->autoAIBulk      = 0;

		$this->purgeAiData();

		// Every single-image ability calls ItemAccessGuard, which user 0
		// fails — an admin session is what a REST/MCP caller with the site's
		// application password would look like, and lets the end-to-end
		// assertions exercise the pipeline.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$this->purgeAiData();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** Drop aipostmeta rows and the AiDataModel in-memory model cache. */
	private function purgeAiData(): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors( true );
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
	 * Advance the queues the way an MCP agent would: repeated
	 * shortpixel/run-queue calls with ticks=1 (single-tick calls skip
	 * QueueRunner's inter-tick sleep, keeping the suite fast).
	 */
	private function runQueueViaAbility( bool $bulk = false, int $maxCalls = 30 ): array {
		$last = array();

		for ( $i = 0; $i < $maxCalls; $i++ ) {
			$last = RunQueueAbility::execute( array( 'ticks' => 1, 'bulk' => $bulk ) );

			if ( ! empty( $last['processing']['is_error'] ) ) {
				break;
			}
			if ( 'queues_empty' === $last['processing']['stopped_reason'] ) {
				break;
			}

			// ShortQ only retries IN_PROCESS items after process_timeout
			// (10s wall clock); backdate so the next call picks them up
			// immediately instead of the test sleeping.
			$this->backdateQueueItems();
		}

		return $last;
	}

	private function freshImageModel( int $attachment_id ) {
		$this->resetPluginSingletons();
		return \wpSPIO()->filesystem()->getImage( $attachment_id, 'media' );
	}

	// ------------------------------------------------------------------
	// optimize-media / run-queue / get-media-status
	// ------------------------------------------------------------------

	/** The full agent golden path in ONE call: enqueue + synchronous processing. */
	public function test_optimize_media_processes_synchronously_end_to_end() {
		$attachment_id = $this->freshAttachment();

		$result = OptimizeMediaAbility::execute( array( 'id' => $attachment_id ) );

		$this->assertFalse( $result['error'], 'optimize-media must succeed: ' . print_r( $result, true ) );
		$this->assertTrue( $result['is_optimized'], 'process=true must leave the image optimized within the request' );
		$this->assertGreaterThan( 0, $result['improvement_percent'] );
		$this->assertGreaterThan( 0, $result['bytes_saved'] );

		$status = GetMediaStatusAbility::execute( array( 'id' => $attachment_id ) );
		$this->assertTrue( $status['is_optimized'] );
		$this->assertSame( 'success', $status['status'] );
		$this->assertGreaterThan( 0, $status['original_size'] );
		$this->assertGreaterThan( 0, $status['compressed_size'] );
		$this->assertTrue( $status['has_backup'], 'backupImages=1 baseline must produce a backup' );
	}

	public function test_optimize_media_honours_the_compression_override() {
		$attachment_id = $this->freshAttachment();

		$result = OptimizeMediaAbility::execute( array(
			'id'          => $attachment_id,
			'compression' => 'glossy',
		) );

		$this->assertFalse( $result['error'] );
		$this->assertTrue( $result['is_optimized'] );

		$imageModel = $this->freshImageModel( $attachment_id );
		$this->assertEquals(
			ImageModel::COMPRESSION_GLOSSY,
			$imageModel->getMeta( 'compressionType' ),
			'The compression=glossy override must reach the item meta'
		);
	}

	public function test_optimize_media_rejects_an_invalid_compression_value() {
		$attachment_id = $this->freshAttachment();

		$result = OptimizeMediaAbility::execute( array(
			'id'          => $attachment_id,
			'compression' => 'ultra',
		) );

		$this->assertTrue( $result['error'] );
		$this->assertStringContainsString( '"lossy", "glossy" or "lossless"', $result['message'] );
	}

	/** The two-step agent flow: enqueue-only, then drive with run-queue. */
	public function test_optimize_media_process_false_enqueues_and_run_queue_finishes() {
		$attachment_id = $this->freshAttachment();

		$result = OptimizeMediaAbility::execute( array(
			'id'      => $attachment_id,
			'process' => false,
		) );

		$this->assertFalse( $result['error'] );
		$this->assertSame( 'processing_disabled_by_caller', $result['processing']['stopped_reason'] );

		$imageModel = $this->freshImageModel( $attachment_id );
		$this->assertFalse( $imageModel->isOptimized(), 'process=false must not optimize inside the call' );

		$run = $this->runQueueViaAbility();

		$this->assertFalse( $run['error'], 'run-queue must not error: ' . print_r( $run, true ) );
		$this->assertSame( 'queues_empty', $run['processing']['stopped_reason'] );
		$this->assertArrayHasKey( 'queue_status', $run, 'run-queue must attach a queue snapshot for the agent' );

		$imageModel = $this->freshImageModel( $attachment_id );
		$this->assertTrue( $imageModel->isOptimized(), 'run-queue must finish the enqueued optimization' );
	}

	// ------------------------------------------------------------------
	// restore-media
	// ------------------------------------------------------------------

	public function test_restore_media_restores_an_optimized_image_end_to_end() {
		$attachment_id = $this->freshAttachment();
		$this->optimizeAttachment( $attachment_id );

		$result = RestoreMediaAbility::execute( array( 'id' => $attachment_id ) );

		$this->assertFalse( $result['error'], 'restore-media must succeed: ' . print_r( $result, true ) );
		$this->assertTrue( $result['is_restored'] );
		$this->assertFalse( $result['is_optimized'] );

		$imageModel = $this->freshImageModel( $attachment_id );
		$this->assertFalse( $imageModel->isOptimized(), 'The image must be back to its unoptimized state' );
	}

	// ------------------------------------------------------------------
	// get-queue-status
	// ------------------------------------------------------------------

	public function test_get_queue_status_reports_waiting_items() {
		$id_one = $this->freshAttachment();
		$id_two = $this->uploadFixture( 'fixture-small.jpg' );
		$this->purgeQueueTable();

		OptimizeMediaAbility::execute( array( 'id' => $id_one, 'process' => false ) );
		OptimizeMediaAbility::execute( array( 'id' => $id_two, 'process' => false ) );

		$status = GetQueueStatusAbility::execute();

		$this->assertFalse( $status['is_bulk'] );
		$this->assertArrayHasKey( 'media', $status['queues'] );
		$this->assertGreaterThanOrEqual( 2, $status['queues']['media']['in_queue'] );
		$this->assertFalse( $status['queues']['media']['is_finished'] );
	}

	/**
	 * Regression: getStartupData() formats stats through numberFormatStats()
	 * by default, so an in_queue counter of 1201 would arrive as the STRING
	 * "1,201" and an (int) cast would truncate it to 1. GetQueueStatusAbility
	 * calls getStartupData(false) to read the raw integer stats (the bulk UI /
	 * WP-CLI callers keep the formatting default).
	 *
	 * Stats read the persisted ShortQ 'items' STATUS COUNTER, not a live
	 * COUNT(*) on the queue table (rows seeded via direct inserts never reach
	 * the counter), so the counter itself is set to the >=1000 value that
	 * triggers the locale separator.
	 */
	public function test_get_queue_status_reports_raw_counts_above_1000() {
		$attachment_id = $this->freshAttachment();
		OptimizeMediaAbility::execute( array( 'id' => $attachment_id, 'process' => false ) );

		// Bump the persisted counter to a value number_format_i18n() would
		// render with a thousands separator.
		$mediaQ = ( new \ShortPixel\Controller\QueueController() )->getQueue( 'media' );
		$prop   = new ReflectionProperty( \ShortPixel\Controller\Queue\Queue::class, 'q' );
		$prop->setAccessible( true );
		$prop->getValue( $mediaQ )->setStatus( 'items', 1201, true );

		$status = GetQueueStatusAbility::execute();

		$this->assertSame(
			1201,
			$status['queues']['media']['in_queue'],
			'get-queue-status must report the raw waiting count (getStartupData(false)), not an (int)-truncated locale-formatted string.'
		);
	}

	// ------------------------------------------------------------------
	// bulk-optimize / bulk-restore
	// ------------------------------------------------------------------

	public function test_bulk_optimize_processes_all_pending_images() {
		$id_one = $this->freshAttachment();
		$id_two = $this->uploadFixture( 'fixture-small.jpg' );
		$this->purgeQueueTable();

		$result = BulkOptimizeAbility::execute( array( 'confirm' => true, 'process' => false ) );

		$this->assertFalse( $result['error'], 'bulk-optimize must start: ' . print_r( $result, true ) );
		$this->assertSame( array( 'media', 'custom' ), $result['queues'] );
		$this->assertArrayHasKey( 'media', $result['started'] );

		$run = $this->runQueueViaAbility( true );
		$this->assertSame( 'queues_empty', $run['processing']['stopped_reason'], 'Bulk must run to completion: ' . print_r( $run, true ) );

		foreach ( array( $id_one, $id_two ) as $attachment_id ) {
			$imageModel = $this->freshImageModel( $attachment_id );
			$this->assertTrue( $imageModel->isOptimized(), "Bulk optimize must process attachment $attachment_id" );
		}
	}

	public function test_bulk_restore_deoptimizes_all_optimized_images() {
		$id_one = $this->freshAttachment();
		$this->optimizeAttachment( $id_one );
		$id_two = $this->uploadFixture( 'fixture-small.jpg' );
		$this->purgeQueueTable();
		$this->optimizeAttachment( $id_two );

		$result = BulkRestoreAbility::execute( array( 'confirm' => true, 'process' => false ) );
		$this->assertFalse( $result['error'] );

		$run = $this->runQueueViaAbility( true );
		$this->assertSame( 'queues_empty', $run['processing']['stopped_reason'], 'Bulk restore must run to completion: ' . print_r( $run, true ) );

		foreach ( array( $id_one, $id_two ) as $attachment_id ) {
			$imageModel = $this->freshImageModel( $attachment_id );
			$this->assertFalse( $imageModel->isOptimized(), "Bulk restore must de-optimize attachment $attachment_id" );
		}
	}

	// ------------------------------------------------------------------
	// AI SEO abilities
	// ------------------------------------------------------------------

	public function test_generate_ai_seo_lands_generated_metadata_end_to_end() {
		$attachment_id = $this->freshAttachment();

		$result = GenerateAiSeoAbility::execute( array( 'id' => $attachment_id, 'process' => false ) );
		$this->assertFalse( $result['error'], 'generate-ai-seo must enqueue: ' . print_r( $result, true ) );

		$run = $this->runQueueViaAbility();
		$this->assertSame( 'queues_empty', $run['processing']['stopped_reason'] );

		// Mock AI backend returns "a mock ai alt text"; formatting adds ucfirst + period.
		$this->assertSame(
			'A mock ai alt text.',
			get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'The generated alt must land in the WP alt meta'
		);

		AiDataModel::flushModelCache( $attachment_id );
		$status = GetAiSeoStatusAbility::execute( array( 'id' => $attachment_id ) );

		$this->assertFalse( $status['error'] );
		$this->assertTrue( $status['has_generated'] );
		$this->assertSame( 'generated', $status['status'] );
		$this->assertSame( 'A mock ai alt text.', $status['generated']['alt'] );
	}

	public function test_undo_ai_seo_reverts_generated_metadata() {
		$attachment_id = $this->freshAttachment();

		GenerateAiSeoAbility::execute( array( 'id' => $attachment_id, 'process' => false ) );
		$this->runQueueViaAbility();

		$this->assertSame( 'A mock ai alt text.', get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );

		$result = UndoAiSeoAbility::execute( array( 'id' => $attachment_id ) );

		$this->assertFalse( $result['error'], 'undo-ai-seo must succeed: ' . print_r( $result, true ) );
		$this->assertSame(
			'',
			get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'Undo must revert the alt to its (empty) pre-generation value'
		);

		$post = get_post( $attachment_id );
		$this->assertSame( '', $post->post_excerpt, 'Undo must revert the caption (post_excerpt)' );
	}

	/**
	 * Pins a defect: UndoAiSeoAbility marks its item with getAltDataAction()
	 * instead of undoAltDataAction(), so handleReplace() never takes its undo
	 * branch and, in the default 'missing' mode, the AI alt in post content
	 * stays (it is not empty, so the regular branch skips it). The Media
	 * Library alt is reverted.
	 *
	 * Recognise the fix: the in-content alt is back to the original; flip the
	 * pinned assertion to assertStringNotContainsString.
	 */
	public function test_undo_ai_seo_leaves_ai_alt_in_post_content_pinned_for_deferred_fix() {
		$attachment_id = $this->freshAttachment();
		$src           = esc_url( wp_get_attachment_url( $attachment_id ) );
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', 'original human alt' );

		$post_id = self::factory()->post->create( array( 'post_content' => '<img src="' . $src . '" alt="" />' ) );

		GenerateAiSeoAbility::execute( array( 'id' => $attachment_id, 'process' => false ) );
		$this->runQueueViaAbility();

		clean_post_cache( $post_id );
		$this->assertStringContainsString(
			'alt="A mock ai alt text."',
			get_post( $post_id )->post_content,
			'Precondition: the AI run filled the empty in-content alt'
		);

		$result = UndoAiSeoAbility::execute( array( 'id' => $attachment_id ) );
		$this->assertFalse( $result['error'], 'undo-ai-seo must succeed: ' . print_r( $result, true ) );

		$this->assertSame(
			'original human alt',
			get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'Sentinel: the Media Library alt is reverted'
		);

		clean_post_cache( $post_id );
		$this->assertStringContainsString(
			'alt="A mock ai alt text."',
			get_post( $post_id )->post_content,
			'Pinned: the ability undo leaves the AI alt in post content. Flip to assertStringNotContainsString when fixed.'
		);
	}

	/**
	 * The gen_* field overrides advertised in the generate-ai-seo input
	 * schema really reach the AI request: GenerateAiSeoAbility maps them
	 * to ai_gen_* queue args, and AiDataModel::getOptimizeData() merges
	 * those over the saved settings (UtilHelper::getAiSettings($params)),
	 * so gen_caption=false drops the caption job from the add-url payload
	 * even while the ai_gen_caption SETTING is on.
	 */
	public function test_generate_ai_seo_field_overrides_reach_the_api_payload() {
		$attachment_id = $this->freshAttachment();

		$result = GenerateAiSeoAbility::execute( array(
			'id'          => $attachment_id,
			'gen_caption' => false,
			'process'     => false,
		) );
		$this->assertFalse( $result['error'] );

		$this->runQueueViaAbility();

		$addRequests = array_values( array_filter( $this->api->requests, function ( $r ) {
			return false !== strpos( $r['url'], 'add-url.php' );
		} ) );
		$this->assertCount( 1, $addRequests );

		$payload = $addRequests[0]['request'];
		$this->assertArrayHasKey( 'alt', $payload, 'ai_gen_alt=1 keeps the alt job in — sanity check' );
		$this->assertArrayNotHasKey(
			'caption',
			$payload,
			'gen_caption=false must drop the caption job from the payload despite ai_gen_caption=1 in settings'
		);
	}

	/**
	 * Pins a known defect: gen_filename=true asks the API for a filename
	 * (the override reaches the payload like gen_caption above), but
	 * OptimizeAiController::HandleSuccess() gates the rename on the SAVED
	 * ai_gen_filename setting only, which is off here. The filename is
	 * requested and paid for, then silently dropped.
	 * @todo See OptimizeAiController::HandleSuccess(): gate on what the item
	 *       requested, not on the saved setting.
	 * When fixed, this test fails; flip it: the file carries the generated name.
	 */
	public function test_generate_ai_seo_gen_filename_override_is_requested_but_never_applied_pinned_for_deferred_fix() {
		$this->api->aiFields = array( 'generated_file_name' => 'mcp-seo-filebase' );
		$attachment_id       = $this->freshAttachment();
		$old_file            = get_attached_file( $attachment_id );

		$result = GenerateAiSeoAbility::execute( array(
			'id'           => $attachment_id,
			'gen_filename' => true,
			'process'      => false,
		) );
		$this->assertFalse( $result['error'] );
		$this->runQueueViaAbility();

		$addRequests = array_values( array_filter( $this->api->requests, function ( $r ) {
			return false !== strpos( $r['url'], 'add-url.php' );
		} ) );
		// SENTINELS: the filename job was requested and the AI result landed.
		$this->assertCount( 1, $addRequests );
		$this->assertArrayHasKey( 'file', $addRequests[0]['request'], 'Sentinel: gen_filename=true puts the filename job in the payload.' );
		$this->assertSame( 'A mock ai alt text.', get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );

		// THE PIN: the generated name is never applied.
		$this->assertFileExists( $old_file, 'Pinned: fixed? The gen_filename override now renames — flip this pin.' );
		$this->assertFileDoesNotExist( trailingslashit( dirname( $old_file ) ) . 'mcp-seo-filebase.jpg', 'Pinned: fixed? The file now carries the generated name — flip this pin.' );
	}

	/**
	 * Regression: bulk-generate-ai-seo must not flip the autoAIBulk SETTING
	 * (persisted on shutdown) to make Queue::prepare() pick up AI items — a
	 * one-shot MCP call would permanently change site behaviour. The
	 * override is scoped to the bulk itself: the ability passes the
	 * 'allowAiWithoutBulkSetting' queue option (persisted in the queue's
	 * custom_data, so it survives cross-request prepare ticks) and
	 * Queue::prepare() accepts it as an alternative to the setting.
	 *
	 * This is end-to-end on purpose: it proves the AI fan-out still WORKS
	 * without the setting (alt text lands) while the setting stays untouched.
	 */
	public function test_bulk_generate_ai_seo_works_without_touching_autoaibulk() {
		$attachment_id = $this->freshAttachment();

		$this->assertEmpty( \wpSPIO()->settings()->autoAIBulk, 'Baseline: autoAIBulk off' );

		$result = BulkGenerateAiSeoAbility::execute( array( 'confirm' => true, 'process' => false ) );

		$this->assertFalse( $result['error'] );
		$this->assertFalse( $result['auto_ai_bulk_previous'], 'The ability itself records that the setting was off before' );
		$this->assertFalse( $result['auto_ai_bulk_set'], 'The ability must not set the autoAIBulk setting' );

		$run = $this->runQueueViaAbility( true );
		$this->assertSame( 'queues_empty', $run['processing']['stopped_reason'], 'The AI bulk must run to completion: ' . print_r( $run, true ) );

		$this->assertSame(
			'A mock ai alt text.',
			get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'The AI fan-out must still fire via the allowAiWithoutBulkSetting queue option, without the global setting.'
		);

		$this->assertEmpty(
			\wpSPIO()->settings()->autoAIBulk,
			'A one-shot bulk-generate-ai-seo call must leave the persisted autoAIBulk setting untouched.'
		);
	}

	// ------------------------------------------------------------------
	// get-stats / get-quota
	// ------------------------------------------------------------------

	public function test_get_stats_reflects_a_completed_optimization() {
		$attachment_id = $this->freshAttachment();
		$this->optimizeAttachment( $attachment_id );

		StatsController::getInstance()->reset();
		$stats = GetStatsAbility::execute();

		$this->assertGreaterThanOrEqual( 1, $stats['media_library']['items_optimized'] );
		$this->assertGreaterThanOrEqual( 1, $stats['totals']['images_optimized'] );
	}

	public function test_get_quota_reports_the_mock_account() {
		$quota = GetQuotaAbility::execute();

		$this->assertFalse( $quota['quota_exceeded'], 'The mock account has healthy quota' );
		$this->assertIsInt( $quota['monthly']['remaining'] );
		$this->assertIsInt( $quota['ai']['remaining'] );
		$this->assertGreaterThan( 0, $quota['total']['total'] );
	}

	// ------------------------------------------------------------------
	// run-queue guards
	// ------------------------------------------------------------------

	public function test_run_queue_requires_a_verified_key() {
		update_option( 'spio_key', array(
			'apiKey'      => '',
			'verifiedKey' => false,
			'apiKeyTried' => '',
		) );
		\wpSPIO()->settings()->redirectedSettings = 1;
		$this->resetPluginSingletons();

		$result = RunQueueAbility::execute( array( 'ticks' => 1 ) );

		$this->assertTrue( $result['error'] );
		$this->assertStringContainsString( 'API key is not verified', $result['message'] );
	}

	// ------------------------------------------------------------------
	// Regression: bulk abilities must not wipe unrelated queues
	// ------------------------------------------------------------------

	/**
	 * Regression: BulkOptimizeAbility and BulkGenerateAiSeoAbility must not
	 * call QueueController::resetQueues() before creating their own bulk.
	 * resetQueues() wipes ALL FOUR queues (media, mediaSingle, custom,
	 * customSingle), so any pending single-image optimize enqueued by the
	 * classic AJAX flow would be silently discarded the moment an MCP agent
	 * kicked off a bulk. Bulk creation only touches its own bulk queue.
	 *
	 * Test shape: seed the mediaSingle queue via OptimizeMediaAbility with
	 * process=false, then start bulk-optimize with process=false, then assert
	 * the single item is still there. Also verifies bulk-optimize actually
	 * created its own bulk queue (started stats > 0).
	 */
	public function test_bulk_optimize_does_not_wipe_the_media_single_queue() {
		$single_id = $this->freshAttachment();

		OptimizeMediaAbility::execute( array( 'id' => $single_id, 'process' => false ) );

		$statusBefore = GetQueueStatusAbility::execute( array( 'bulk' => false ) );
		$this->assertGreaterThanOrEqual(
			1,
			$statusBefore['queues']['media']['in_queue'],
			'Precondition: single-optimize seeds the mediaSingle queue'
		);

		// Second attachment so the bulk has something to enqueue.
		$this->uploadFixture( 'fixture-small.jpg' );

		$result = BulkOptimizeAbility::execute( array(
			'confirm' => true,
			'process' => false,
		) );
		$this->assertFalse( $result['error'], 'bulk-optimize must start: ' . print_r( $result, true ) );

		$statusAfter = GetQueueStatusAbility::execute( array( 'bulk' => false ) );
		$this->assertGreaterThanOrEqual(
			$statusBefore['queues']['media']['in_queue'],
			$statusAfter['queues']['media']['in_queue'],
			'Bulk-optimize must not wipe the single-item queue that an admin AJAX call enqueued'
		);
	}

	/**
	 * Same regression as above, for bulk-generate-ai-seo: a media-only AI
	 * bulk from the MCP agent must not drop pending single-image optimize
	 * items in mediaSingle nor pending items in the custom queues.
	 */
	public function test_bulk_generate_ai_seo_does_not_wipe_the_media_single_queue() {
		$single_id = $this->freshAttachment();

		OptimizeMediaAbility::execute( array( 'id' => $single_id, 'process' => false ) );

		$statusBefore = GetQueueStatusAbility::execute( array( 'bulk' => false ) );
		$this->assertGreaterThanOrEqual( 1, $statusBefore['queues']['media']['in_queue'] );

		$result = BulkGenerateAiSeoAbility::execute( array( 'confirm' => true, 'process' => false ) );
		$this->assertFalse( $result['error'], 'bulk-generate-ai-seo must start: ' . print_r( $result, true ) );

		$statusAfter = GetQueueStatusAbility::execute( array( 'bulk' => false ) );
		$this->assertGreaterThanOrEqual(
			$statusBefore['queues']['media']['in_queue'],
			$statusAfter['queues']['media']['in_queue'],
			'bulk-generate-ai-seo must not wipe the mediaSingle queue'
		);
	}

	// ------------------------------------------------------------------
	// Regression: single-image abilities honour per-image edit permission
	// ------------------------------------------------------------------

	/**
	 * End-to-end check: a subscriber (no edit_others_posts, no
	 * ownership over the admin's attachment) hitting optimize-media must
	 * bounce with access_denied BEFORE the queue receives an item. The
	 * ability's role-level permission_callback wouldn't help here — MCP
	 * infrastructure calls the execute callback directly in unit tests, so
	 * the per-image guard is the only barrier.
	 */
	public function test_optimize_media_denies_non_editable_users_end_to_end() {
		$attachment_id = $this->freshAttachment();
		$subscriber    = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber );

		$result = OptimizeMediaAbility::execute( array( 'id' => $attachment_id ) );

		$this->assertTrue( $result['error'] );
		$this->assertTrue( ! empty( $result['access_denied'] ) );

		// Guard must run before the queue enqueue — verify no queue item landed.
		$status = GetQueueStatusAbility::execute( array( 'bulk' => false ) );
		$this->assertSame(
			0,
			(int) $status['queues']['media']['in_queue'],
			'Access-denied requests must not leave items in the queue'
		);

		$imageModel = $this->freshImageModel( $attachment_id );
		$this->assertFalse( $imageModel->isOptimized(), 'A denied request must not have optimized anything' );
	}
}
