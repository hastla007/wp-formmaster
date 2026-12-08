<?php
/**
 * Schema version 4 (REV-FC-25): indexes created (created_gmt,id) and user_id on fc_entries,
 * added by an additive, repeatable migration step.
 *
 * @package FormCaptain
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.DirectDatabaseQuery, WordPress.DB.SchemaChange

namespace FormCaptain\Tests\Integration\Entries;

use FormCaptain\Database\Migrator;
use FormCaptain\Database\Schema;
use FormCaptain\Database\Tables;
use FormCaptain\Tests\Integration\TestCase;

final class EntryIndexesTest extends TestCase {

	/** Indexes of a table as "name:seq:column", sorted. */
	private static function keys( string $table ): array {
		global $wpdb;
		$keys = array_map( static fn( array $k ): string => $k['Key_name'] . ':' . $k['Seq_in_index'] . ':' . $k['Column_name'], $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ) );
		sort( $keys );
		return $keys;
	}

	/** Entries table as of schema v3 (without the v4 indexes). */
	private static function v3_definition(): string {
		$sql = str_replace( array( ",\n  KEY created (created_gmt,id)", ",\n  KEY user_id (user_id)" ), '', Schema::definitions()[ Tables::ENTRIES ] );
		self::assertStringNotContainsString( 'KEY created', $sql );
		self::assertStringNotContainsString( 'KEY user_id', $sql );
		return $sql;
	}

	public function test_fresh_install_has_the_v4_indexes(): void {
		$keys = self::keys( Tables::name( Tables::ENTRIES ) );
		$this->assertContains( 'created:1:created_gmt', $keys );
		$this->assertContains( 'created:2:id', $keys );
		$this->assertContains( 'user_id:1:user_id', $keys );
		$this->assertSame( 4, Migrator::TARGET_VERSION );
	}

	public function test_upgrade_from_v3_adds_the_indexes_and_matches_a_fresh_install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$real = $wpdb->prefix;
		try {
			$wpdb->prefix = $real . 'fcfresh_';
			dbDelta( Schema::definitions()[ Tables::ENTRIES ] );
			$fresh = self::keys( Tables::name( Tables::ENTRIES ) );

			$wpdb->prefix = $real . 'fcv3_';
			$wpdb->query( self::v3_definition() );
			$this->assertNotContains( 'created:1:created_gmt', self::keys( Tables::name( Tables::ENTRIES ) ) );
			( new Migrator() )->migrate_v4();
			( new Migrator() )->migrate_v4(); // idempotent
			$upgraded = self::keys( Tables::name( Tables::ENTRIES ) );
		} finally {
			foreach ( array( 'fcfresh_', 'fcv3_' ) as $p ) {
				$wpdb->query( 'DROP TABLE IF EXISTS ' . $real . $p . Tables::ENTRIES );
			}
			$wpdb->prefix = $real;
		}
		$this->assertSame( $fresh, $upgraded );
	}

	public function test_migrator_upgrades_a_v3_installation_and_verifies_the_indexes(): void {
		global $wpdb;
		$table    = Tables::name( Tables::ENTRIES );
		$before   = self::keys( $table );
		$migrator = new Migrator();
		try {
			$wpdb->query( "ALTER TABLE {$table} DROP INDEX created, DROP INDEX user_id" );
			update_option( Migrator::OPTION_VERSION, 3 );
			$this->assertTrue( $migrator->needs_migration() );

			$verify = new \ReflectionMethod( Migrator::class, 'verify' );
			try {
				$verify->invoke( $migrator, 4 );
				$this->fail( 'verify(4) must detect the missing indexes' );
			} catch ( \RuntimeException $e ) {
				$this->assertStringContainsString( 'missing_index:entries.created', $e->getMessage() );
			}

			$this->assertTrue( $migrator->migrate() );
			$this->assertSame( 4, $migrator->installed_version() );
			$this->assertSame( $before, self::keys( $table ) );
			$this->assertTrue( $migrator->migrate(), 'repeatable' );
		} finally {
			$migrator->migrate_v4();
			update_option( Migrator::OPTION_VERSION, Migrator::TARGET_VERSION );
			delete_option( Migrator::OPTION_STATE );
			$wpdb->query( 'COMMIT' ); // ALTER committed the test transaction implicitly.
		}
	}
}
