<?php
/**
 * Consents Cleaner.
 *
 * @author tobiashaas <https://github.com/tobiashaas>
 * @copyright 2026 Pressidium
 */

namespace Pressidium\WP\CookieConsent;

use Pressidium\WP\CookieConsent\Database\Tables\Consents_Table;
use Pressidium\WP\CookieConsent\Hooks\Actions;
use Pressidium\WP\CookieConsent\Logging\Logger;

if ( ! defined( 'ABSPATH' ) ) {
    die( 'Forbidden' );
}

/**
 * Consents_Cleaner class.
 *
 * Deletes consent records once their retention period is over.
 *
 * @since 2.1.0
 */
class Consents_Cleaner implements Actions {

    /**
     * @var string Hook of the scheduled event.
     */
    const CRON_HOOK = 'pressidium_cookie_consent_delete_expired_consents';

    /**
     * @var Settings Instance of `Settings`.
     */
    private Settings $settings;

    /**
     * @var Consents_Table Instance of `Consents_Table`.
     */
    private Consents_Table $consents_table;

    /**
     * @var Logger Instance of `Logger`.
     */
    private Logger $logger;

    /**
     * Consents_Cleaner constructor.
     *
     * @param Settings       $settings       Instance of `Settings`.
     * @param Consents_Table $consents_table Instance of `Consents_Table`.
     * @param Logger         $logger         Instance of `Logger`.
     */
    public function __construct( Settings $settings, Consents_Table $consents_table, Logger $logger ) {
        $this->settings       = $settings;
        $this->consents_table = $consents_table;
        $this->logger         = $logger;
    }

    /**
     * Return the number of days to keep consent records for.
     *
     * A record is needed as proof for as long as the visitor's consent cookie
     * is valid, so we never go below the current cookie expiration.
     *
     * @return int Number of days, or `0` to keep records indefinitely.
     */
    private function get_retention_days(): int {
        $settings       = $this->settings->get();
        $retention_days = (int) ( $settings['pressidiumOptions']['consentRetentionDays'] ?? 0 );

        if ( $retention_days <= 0 ) {
            return 0;
        }

        return max( $retention_days, (int) ( $settings['cookie']['expiresAfterDays'] ?? 0 ) );
    }

    /**
     * Schedule the daily cleanup if there is a retention period, unschedule it otherwise.
     *
     * Deleted records can't be restored, so the first cleanup is a day away. The
     * retention period is an argument of the event, so changing it schedules
     * a new event and leaves another day to correct a mistyped value.
     *
     * @return void
     */
    public function maybe_schedule_cleanup(): void {
        $retention_days = $this->get_retention_days();

        if ( $retention_days > 0 && wp_next_scheduled( self::CRON_HOOK, array( $retention_days ) ) ) {
            // Already scheduled for the current retention period, bail early
            return;
        }

        wp_unschedule_hook( self::CRON_HOOK );

        if ( $retention_days > 0 ) {
            wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::CRON_HOOK, array( $retention_days ) );
        }
    }

    /**
     * Delete the consent records whose retention period is over.
     *
     * @param int $retention_days Number of days to keep consent records for.
     *
     * @return void
     */
    public function delete_expired_records( int $retention_days ): void {
        $deleted = $this->consents_table->delete_records_older_than( $retention_days );

        if ( $deleted === false ) {
            $this->logger->error( 'Could not delete expired consent records from the database' );
            return;
        }

        if ( $deleted > 0 ) {
            $this->logger->info( sprintf( 'Deleted %d expired consent records', $deleted ) );
        }
    }

    /**
     * Return the actions to register.
     *
     * @return array<string, array{0: string, 1?: int, 2?: int}>
     */
    public function get_actions(): array {
        return array(
            'init'          => array( 'maybe_schedule_cleanup' ),
            self::CRON_HOOK => array( 'delete_expired_records' ),
        );
    }

}
