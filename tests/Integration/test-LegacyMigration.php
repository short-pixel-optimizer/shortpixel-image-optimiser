<?php
/**
 * Integration tests: legacy → modern data migration.
 *
 * Three migration surfaces exist in the current code:
 *
 *  1. API key: ApiKeyModel::loadKey() consolidates the old per-option
 *     storage (wp-short-pixel-apiKey / -verifiedKey / -apiKeyTried) into
 *     the single 'spio_key' option on first load, deleting the old rows.
 *  2. Settings: SettingsModel::check() renames the legacy 'keepExif'
 *     setting to 'exif' inside the 'spio_settings' row on load.
 *  3. Optimization data: MediaLibraryModel::checkLegacy() migrates the
 *     pre-5.0 'ShortPixel' block stored inside _wp_attachment_metadata
 *     into shortpixel_postmeta rows when an image without a DB record is
 *     loaded. Triggered automatically from loadMeta()'s no-metadata branch.
 *  4. Quota: before the quota moved to the `spio_quota_data` option it was
 *     cached as an array in the `quotaData` transient, which is now only the
 *     refresh trigger. Nothing converts it: right after the update the
 *     option is missing, so the first load asks the API once. That load
 *     must not raise PHP notices, warnings or deprecations.
 *
 * loadMeta() reloads the freshly saved DB meta after a successful
 * checkLegacy(), and checkLegacy() populates $this->thumbnails via
 * loadThumbnailsFromWP() when the property is still empty, so thumbsOptList
 * migrates too — every thumbnail row gets its SUCCESS status. check() also
 * writes the renamed exif value back into the returned settings array, so a
 * migrated keepExif choice persists. checkLegacy() does not write an
 * 'improvement' meta — improvement is computed from originalSize via
 * getImprovement().
 *
 * @package Shortpixel_Image_Optimiser
 */

use ShortPixel\Controller\ApiKeyController;
use ShortPixel\Controller\QuotaController;
use ShortPixel\Model\Image\ImageModel;

class LegacyMigrationTest extends SPIO_IntegrationTestCase {

	// -------------------------------------------------------------------
	// 1. API key migration (per-option → spio_key)
	// -------------------------------------------------------------------

	public function test_legacy_api_key_options_migrate_to_consolidated_option() {
		$legacyKey = str_repeat( 'b', 20 );

		// A pre-migration install: no consolidated option, only the old rows.
		delete_option( 'spio_key' );
		update_option( 'wp-short-pixel-apiKey', $legacyKey );
		update_option( 'wp-short-pixel-verifiedKey', true );
		update_option( 'wp-short-pixel-apiKeyTried', '' );

		$this->resetPluginSingletons();
		$controller = ApiKeyController::getInstance(); // constructor runs loadKey()

		$row = get_option( 'spio_key' );
		$this->assertIsArray( $row, 'loadKey() must write the consolidated spio_key option on first run.' );
		$this->assertSame( $legacyKey, $row['apiKey'], 'The legacy key value must carry over into spio_key.' );
		$this->assertTrue( (bool) $row['verifiedKey'], 'The legacy verified state must carry over.' );

		$this->assertSame( 'GONE', get_option( 'wp-short-pixel-apiKey', 'GONE' ), 'The legacy apiKey option must be deleted after migration.' );
		$this->assertSame( 'GONE', get_option( 'wp-short-pixel-verifiedKey', 'GONE' ), 'The legacy verifiedKey option must be deleted after migration.' );
		$this->assertSame( 'GONE', get_option( 'wp-short-pixel-apiKeyTried', 'GONE' ), 'The legacy apiKeyTried option must be deleted after migration.' );

		$this->assertTrue( $controller->keyIsVerified(), 'A verified legacy key must stay verified through the migration.' );
	}

	// -------------------------------------------------------------------
	// 2. Settings rename: keepExif → exif
	// -------------------------------------------------------------------

	public function test_legacy_keepexif_setting_is_renamed_on_load() {
		$row = get_option( 'spio_settings', array() );
		unset( $row['exif'] );
		$row['keepExif'] = 0; // "remove EXIF" — differs from the new default (1).
		update_option( 'spio_settings', $row );

		$this->resetPluginSingletons();
		$settings = \wpSPIO()->settings();

		// check() writes the renamed value into the returned settings array
		// too (`$settings['exif'] = $settings['keepExif']`), so load() does
		// not discard the migration — keepExif=0 carries over.
		$this->assertSame( 0, (int) $settings->exif, 'The migrated keepExif=0 value must survive as exif=0.' );

		// After the shutdown save the legacy key is gone and the renamed
		// value is persisted.
		$settings->onShutdown();
		$saved = get_option( 'spio_settings' );
		$this->assertArrayNotHasKey( 'keepExif', $saved, 'The legacy keepExif key must be removed from the persisted settings.' );
		$this->assertArrayHasKey( 'exif', $saved, 'The renamed exif value must reach the persisted settings.' );
		$this->assertSame( 0, (int) $saved['exif'], 'The persisted exif value must keep the migrated keepExif=0 choice.' );
	}

	// -------------------------------------------------------------------
	// 3. Legacy optimization data (checkLegacy)
	// -------------------------------------------------------------------

	/** Seed a legacy 'ShortPixel' block into an attachment's WP metadata. */
	private function seedLegacyBlock( int $attachment_id, array $block, $improvement = null ): array {
		$metadata = wp_get_attachment_metadata( $attachment_id );
		$metadata['ShortPixel'] = $block;
		if ( null !== $improvement ) {
			$metadata['ShortPixelImprovement'] = $improvement;
		}
		wp_update_attachment_metadata( $attachment_id, $metadata );
		return $metadata;
	}

	/** status values of all shortpixel_postmeta rows for an attachment. */
	private function postmetaStatuses( int $attachment_id ): array {
		global $wpdb;
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare( "SELECT status FROM {$wpdb->prefix}shortpixel_postmeta WHERE attach_id = %d", $attachment_id )
			)
		);
	}

	public function test_legacy_optimized_attachment_migrates_into_modern_meta() {
		$id       = $this->uploadFixture( 'fixture-small.jpg' );
		$metadata = wp_get_attachment_metadata( $id );
		$this->assertNotEmpty( $metadata['sizes'], 'The fixture must generate thumbnails for the thumbsOptList part of the migration.' );

		$thumbFiles = array();
		foreach ( $metadata['sizes'] as $size ) {
			$thumbFiles[] = $size['file'];
		}

		$legacyDate = '2021-05-04 10:00:00';
		$this->seedLegacyBlock(
			$id,
			array(
				'type'          => 'lossy',
				'date'          => $legacyDate,
				'exifKept'      => 1,
				'thumbsOptList' => $thumbFiles,
			),
			'25' // legacy stored improvement as a string percentage.
		);

		$fileSize = filesize( get_attached_file( $id ) );

		// Loading the model with no DB record triggers checkLegacy() + saveMeta().
		$image = \wpSPIO()->filesystem()->getImage( $id, 'media', false );

		$this->assertTrue( $image->isOptimized(), 'A legacy-optimized attachment must load as optimized after migration.' );
		$this->assertSame( ImageModel::COMPRESSION_LOSSY, (int) $image->getMeta( 'compressionType' ), "Legacy type 'lossy' must map to COMPRESSION_LOSSY." );
		// checkLegacy() does not write an undeclared 'improvement' meta; the percentage is computed from the
		// back-calculated originalSize instead.
		$this->assertEqualsWithDelta( 25.0, (float) $image->getImprovement(), 0.5, 'The legacy improvement percentage must be derivable via getImprovement().' );
		$this->assertTrue( (bool) $image->getMeta( 'wasConverted' ), 'The migrated record must be flagged wasConverted.' );

		// No backup exists, so originalSize is back-calculated from the improvement.
		$this->assertEqualsWithDelta(
			( $fileSize / 75 ) * 100,
			(float) $image->getMeta( 'originalSize' ),
			2.0,
			'originalSize must be back-calculated from the improvement percentage when no backup exists.'
		);

		$this->assertSame(
			strtotime( $legacyDate ),
			(int) $image->getMeta( 'tsOptimized' ),
			'The legacy optimization date must become tsOptimized.'
		);

		// Main + thumbnails must all have migrated DB rows.
		$statuses = $this->postmetaStatuses( $id );
		$this->assertGreaterThanOrEqual( 2, count( $statuses ), 'Migration must write rows for the main image and its thumbnails.' );

		// The main row keeps its migrated SUCCESS status AND checkLegacy()
		// loads the thumbnails
		// from WP before its thumbnail loop, so every thumbsOptList entry
		// migrates with SUCCESS too.
		foreach ( $statuses as $status ) {
			$this->assertSame(
				ImageModel::FILE_STATUS_SUCCESS,
				$status,
				'Every migrated row — main AND thumbnails — must carry FILE_STATUS_SUCCESS.'
			);
		}

		// The re-migration guard must be stamped.
		$this->assertIsNumeric( get_post_meta( $id, '_shortpixel_was_converted', true ), 'Migration must stamp the _shortpixel_was_converted guard.' );
	}

	/**
	 * Migrating a legacy attachment queues the "Migrate optimization data"
	 * notice also when the account is out of quota: the migration needs no
	 * credits, and the quota is not asked for while an image loads.
	 */
	public function test_legacy_migration_queues_the_legacy_notice_without_quota() {
		// Out of quota, with the quota marked as loaded for this request, so
		// hasQuota() answers false from the stored flag and does not refresh it.
		$quota  = \ShortPixel\Controller\QuotaController::getInstance();
		$loaded = ( new ReflectionClass( $quota ) )->getProperty( 'did_quota_load' );
		$loaded->setAccessible( true );
		$loaded->setValue( $quota, true );
		\wpSPIO()->settings()->quotaExceeded = 1;

		// The notice system is shared by the tests of this run: start without the notice.
		\ShortPixel\Notices\NoticeController::removeNoticeByID( 'MSG_CONVERT_LEGACY' );
		$noticeControl = \ShortPixel\Notices\NoticeController::getInstance();
		// SENTINEL: no legacy notice before the migration.
		$this->assertFalse( is_object( $noticeControl->getNoticeByID( 'MSG_CONVERT_LEGACY' ) ), 'Sentinel: no legacy notice is queued yet.' );

		$id = $this->uploadFixture( 'fixture-small.jpg' );
		$this->seedLegacyBlock( $id, array( 'type' => 'lossy', 'date' => '2021-05-04 10:00:00' ), '25' );

		$image = \wpSPIO()->filesystem()->getImage( $id, 'media', false );

		// SENTINEL: the legacy data was migrated.
		$this->assertTrue( (bool) $image->getMeta( 'wasConverted' ), 'Sentinel: the legacy block was migrated.' );
		$this->assertFalse( $quota->hasQuota(), 'Sentinel: the account is still out of quota.' );
		$this->assertIsObject( $noticeControl->getNoticeByID( 'MSG_CONVERT_LEGACY' ), 'The legacy notice is queued although the quota is exceeded.' );
	}

	public function test_waiting_only_legacy_block_is_not_migrated() {
		$id = $this->uploadFixture( 'fixture-small.jpg' );
		$this->seedLegacyBlock( $id, array( 'WaitingProcessing' => true ) );

		$image = \wpSPIO()->filesystem()->getImage( $id, 'media', false );

		$this->assertFalse( $image->isOptimized(), 'A waiting-only legacy block holds no result and must not migrate to optimized.' );
		$this->assertSame( '', (string) get_post_meta( $id, '_shortpixel_was_converted', true ), 'No conversion guard may be stamped when nothing was migrated.' );
	}

	public function test_legacy_error_state_migrates_as_error_not_optimized() {
		$id = $this->uploadFixture( 'fixture-small.jpg' );
		$this->seedLegacyBlock(
			$id,
			array(
				'type'    => 'lossy',
				'ErrCode' => -202,
			),
			'Optimization error' // non-numeric improvement = legacy error message.
		);

		$image = \wpSPIO()->filesystem()->getImage( $id, 'media', false );

		$this->assertFalse( $image->isOptimized(), 'A legacy error state must never migrate into an optimized state.' );
		$this->assertSame( 'Optimization error', $image->getMeta( 'errorMessage' ), 'The legacy error message must carry over.' );
		$this->assertIsNumeric( get_post_meta( $id, '_shortpixel_was_converted', true ), 'The error migration still counts as converted (guard stamped).' );
	}

	// -------------------------------------------------------------------
	// migrate() self-heal checks the ORIGINAL file's own backup, not the
	// main file's.
	// -------------------------------------------------------------------

	/**
	 * Regression: the self-heal pass in MediaLibraryModel::migrate() marks
	 * family members optimized when they have a backup but no SUCCESS
	 * status. The original-file branch probes `hasBackup($originalFile)`;
	 * probing `$backupModel->hasBackup($this)` would check the MAIN
	 * (-scaled) file's backup instead, so an original with its own backup
	 * would never be healed unless the main happened to have one too.
	 *
	 * Shape: optimize a scaled attachment (backups on), then delete the
	 * MAIN's backup and wipe the SPIO rows. Only the ORIGINAL still has a
	 * backup; it must be marked SUCCESS while the main correctly stays
	 * unoptimized.
	 */
	public function test_migrate_selfheal_checks_original_files_own_backup() {
		\wpSPIO()->settings()->backupImages = 1;

		$id = $this->uploadFixture( 'fixture-large.jpg' ); // 3200×2400 → -scaled main + original
		$this->purgeQueueTable();
		$this->optimizeAttachment( $id );

		$image = \wpSPIO()->filesystem()->getImage( $id, 'media', false );
		$this->assertTrue( $image->isScaled(), 'Sentinel: the fixture must produce a -scaled main + original pair.' );

		$mainPath     = get_attached_file( $id );
		$originalPath = wp_get_original_image_path( $id );
		$this->assertNotSame( $mainPath, $originalPath, 'Sentinel: main and original must be distinct files.' );

		$fs        = \wpSPIO()->filesystem();
		$backupDir = $fs->getBackupDirectory( $fs->getFile( $mainPath ) );
		$this->assertNotFalse( $backupDir, 'Sentinel: the backup directory must exist after optimization.' );

		$mainBackup     = trailingslashit( $backupDir->getPath() ) . wp_basename( $mainPath );
		$originalBackup = trailingslashit( $backupDir->getPath() ) . wp_basename( $originalPath );
		$this->assertFileExists( $mainBackup, 'Sentinel: optimization must have backed up the main file.' );
		$this->assertFileExists( $originalBackup, 'Sentinel: optimization must have backed up the ORIGINAL file.' );

		// Craft the shape: only the ORIGINAL keeps its backup.
		unlink( $mainBackup );

		// Wipe this attachment's SPIO rows so nothing reads as optimized.
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM `' . $wpdb->prefix . 'shortpixel_postmeta` WHERE attach_id = %d', $id ) );
		delete_post_meta( $id, '_shortpixel_was_converted' );

		$this->resetPluginSingletons();
		$fs->flushImageCache();

		$image = \wpSPIO()->filesystem()->getImage( $id, 'media', false );
		$this->assertFalse( $image->isOptimized(), 'Precondition: the wiped attachment must not read as optimized.' );

		$image->migrate();

		$this->resetPluginSingletons();
		\wpSPIO()->filesystem()->flushImageCache();
		$image = \wpSPIO()->filesystem()->getImage( $id, 'media', false );

		$this->assertTrue(
			$image->getOriginalFile()->isOptimized(),
			'The original (with its own backup) must be self-healed to SUCCESS by migrate().'
		);
		$this->assertFalse(
			$image->isOptimized(),
			'The main file has no backup and must NOT be marked optimized by the self-heal.'
		);
	}
	// -------------------------------------------------------------------
	// 4. Quota: `quotaData` transient (old storage) → `spio_quota_data`
	// -------------------------------------------------------------------

	/** The quota as the old code cached it: a complete, successful answer. */
	private function legacyQuota( array $overrides = array() ): array {
		return array_merge(
			array(
				'APIKeyValid'            => true,
				'GetSuccess'             => true,
				'Unlimited'              => false,
				'AIUnlimited'            => false,
				'APILastRenewalDate'     => gmdate( 'Y-m-d', time() - 20 * DAY_IN_SECONDS ),
				'DomainCheck'            => 'Accessible',
				'APICallsMade'           => 1,
				'APICallsQuota'          => 1234,
				'APICallsMadeOnTime'     => 0,
				'APICallsQuotaOneTime'   => 0,
				'APICallsMadeOneTime'    => 0,
				'CaptionsCallsMade'      => 0,
				'CaptionsCallsQuota'     => 0,
				'CaptionsCallsRemaining' => 0,
				'APICallsRemaining'      => 1233,
			),
			$overrides
		);
	}

	/**
	 * The state right after the plugin update: the old code's transient
	 * still holds a value, the option does not exist yet, and a new request
	 * starts. The literal 'quotaData' pins the name the old code used.
	 *
	 * @param mixed $legacyValue What the old transient holds.
	 */
	private function simulateUpdateFromTransientStorage( $legacyValue ): void {
		delete_option( QuotaController::OPTION_NAME );
		set_transient( 'quotaData', $legacyValue, HOUR_IN_SECONDS );
		$this->resetPluginSingletons();
	}

	/** api-status.php requests the mock API received. */
	private function quotaRequests(): array {
		return array_values(
			array_filter(
				$this->api->requests,
				function ( $request ) {
					return false !== strpos( (string) $request['url'], 'api-status.php' );
				}
			)
		);
	}

	/**
	 * Run $callback and return every PHP notice, warning and deprecation it
	 * raised. PHPUnit 9 turns notices and warnings into exceptions but not
	 * deprecations (number_format(null) on PHP 8.1+), so they are collected
	 * here instead, all of them.
	 *
	 * @return string[]
	 */
	private function phpIssuesDuring( callable $callback ): array {
		$issues = array();
		set_error_handler(
			function ( $errno, $errstr, $errfile, $errline ) use ( &$issues ) {
				$issues[] = "$errstr ($errfile:$errline)";
				return true;
			}
		);
		try {
			$callback();
		} finally {
			restore_error_handler();
		}
		return $issues;
	}

	/** Old transient values the update can find, from the plain to the broken. */
	public function legacyQuotaTransientProvider(): array {
		return array(
			'complete successful answer'       => array( $this->legacyQuota() ),
			'stored connectivity failure'      => array(
				$this->legacyQuota(
					array(
						'APIKeyValid'   => false,
						'GetSuccess'    => false,
						'Message'       => 'API Key could not be validated due to a connectivity error.',
						'DomainCheck'   => 'NOT Accessible',
						'APICallsQuota' => 0,
						'APICallsMade'  => 0,
					)
				),
			),
			'legacy non-numeric field'         => array( $this->legacyQuota( array( 'APICallsQuota' => '1,234' ) ) ),
			'missing fields (older version)'   => array(
				array(
					'APIKeyValid'   => true,
					'APICallsQuota' => 1234,
					'APICallsMade'  => 1,
				),
			),
			'emptied hanging transient'        => array( '' ),
		);
	}

	/**
	 * Right after the update the first quota load asks the API once, answers
	 * with that result, stores it in the option and sets the trigger. Later
	 * requests use the option. No PHP issue on the way, whatever the old
	 * transient held.
	 *
	 * @dataProvider legacyQuotaTransientProvider
	 */
	public function test_update_from_the_transient_storage_refreshes_the_quota_once_without_php_issues( $legacyValue ) {
		$this->simulateUpdateFromTransientStorage( $legacyValue );
		// SENTINELS: the pre-update state.
		$this->assertSame( $legacyValue, get_transient( 'quotaData' ), 'Sentinel: the old transient is there.' );
		$this->assertFalse( get_option( QuotaController::OPTION_NAME ), 'Sentinel: the option does not exist yet.' );

		$results = array();
		$issues  = $this->phpIssuesDuring(
			function () use ( &$results ) {
				$controller            = QuotaController::getInstance();
				$results['hasQuota']   = $controller->hasQuota();
				$results['quota']      = $controller->getQuota();
				$results['available']  = $controller->getAvailableQuota();
			}
		);

		$this->assertSame( array(), $issues, 'The first quota load after the update raises no PHP issue.' );
		$this->assertCount( 1, $this->quotaRequests(), 'The first load after the update asks the API once.' );
		$this->assertTrue( $results['hasQuota'] );
		$this->assertSame( 10000, $results['quota']->monthly->total, 'The answer of the API is used, not the old transient.' );
		$this->assertSame( 9900, $results['available'] );

		$stored = get_option( QuotaController::OPTION_NAME );
		$this->assertIsArray( $stored, 'The answer is stored in the option.' );
		$this->assertSame( 10000, $stored['APICallsQuota'] );
		$this->assertIsInt( get_transient( 'quotaData' ), 'The old transient is now the refresh trigger.' );

		// The next request uses the option, without asking again.
		$this->resetPluginSingletons();
		$issues = $this->phpIssuesDuring(
			function () use ( &$results ) {
				$results['next'] = QuotaController::getInstance()->getQuota();
			}
		);
		$this->assertSame( array(), $issues );
		$this->assertCount( 1, $this->quotaRequests(), 'The next request does not ask the API.' );
		$this->assertSame( 10000, $results['next']->monthly->total );
	}

	/**
	 * When the API cannot be reached right after the update, there is no
	 * stored quota to keep: the load stores the failure, answers with zeros
	 * and retries after five minutes — again without a PHP issue.
	 *
	 * @dataProvider legacyQuotaTransientProvider
	 */
	public function test_update_from_the_transient_storage_with_an_unreachable_api_answers_with_zeros_without_php_issues( $legacyValue ) {
		$this->simulateUpdateFromTransientStorage( $legacyValue );
		$this->api->wpErrorMessage = 'cURL error 28: Connection timed out';

		$results = array();
		$issues  = $this->phpIssuesDuring(
			function () use ( &$results ) {
				$controller           = QuotaController::getInstance();
				$results['hasQuota']  = $controller->hasQuota();
				$results['quota']     = $controller->getQuota();
				$results['available'] = $controller->getAvailableQuota();
			}
		);

		$this->assertSame( array(), $issues, 'A failed first load after the update raises no PHP issue.' );
		$this->assertCount( 1, $this->quotaRequests(), 'Sentinel: the API was asked.' );
		$this->assertTrue( $results['hasQuota'], 'A failed check does not change the quotaExceeded flag.' );
		$this->assertSame( 0, $results['quota']->monthly->total );
		$this->assertSame( 0, $results['available'] );

		$stored = get_option( QuotaController::OPTION_NAME );
		$this->assertFalse( $stored['GetSuccess'], 'The failure is stored: there was no quota to keep.' );
		$expires = (int) get_option( '_transient_timeout_quotaData' ) - time();
		$this->assertLessThanOrEqual( 5 * MINUTE_IN_SECONDS, $expires, 'The check is retried after five minutes.' );
	}
}
