<?php
/**
 * Smoke tests: admin screens render without notices and escape titles (P2-02, P2-05).
 *
 * @package FormCaptain
 */

declare(strict_types=1);

namespace FormCaptain\Tests\Integration\Forms;

use FormCaptain\Admin\DashboardPage;
use FormCaptain\Admin\EditorPage;
use FormCaptain\Admin\FormsPage;
use FormCaptain\Service\FormService;
use FormCaptain\Tests\Integration\TestCase;

require_once dirname( __DIR__ ) . '/Entries/EntryFixtures.php';

final class AdminRenderTest extends TestCase {

	use \FormCaptain\Tests\Integration\Entries\EntryFixtures;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		set_current_screen( 'toplevel_page_form-captain' );
	}

	public function tear_down(): void {
		unset( $_GET['form'], $_GET['status'], $_GET['s'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	private function render( object $page ): string {
		ob_start();
		$page->render();
		return (string) ob_get_clean();
	}

	/** Other suites may leak committed rows (transactions inside services); start from empty tables. */
	private function empty_tables(): void {
		global $wpdb;
		foreach ( array( \FormCaptain\Database\Tables::FORMS, \FormCaptain\Database\Tables::FORM_VERSIONS, \FormCaptain\Database\Tables::ENTRIES ) as $t ) {
			$wpdb->query( 'DELETE FROM ' . \FormCaptain\Database\Tables::name( $t ) ); // phpcs:ignore WordPress.DB
		}
		delete_option( DashboardPage::STEPS_OPTION );
	}

	public function test_empty_states(): void {
		$this->as_admin();
		$this->empty_tables();
		$dash = $this->render( $this->plugin()->get( DashboardPage::class ) );
		$this->assertStringContainsString( 'Get started', $dash );
		$this->assertStringContainsString( 'No Captain Suite plugins detected', $dash );
		$list = $this->render( $this->plugin()->get( FormsPage::class ) );
		$this->assertStringContainsString( 'Create your first form', $list );
		$this->assertStringContainsString( 'form_captain_form_import', $list );
		$chooser = $this->render( $this->plugin()->get( EditorPage::class ) );
		$this->assertStringContainsString( 'template=quote', $chooser );
	}

	public function test_list_and_editor_with_forms(): void {
		$this->as_admin();
		$service = $this->plugin()->get( FormService::class );
		$id      = $service->create_blank( 'Hello <script>alert(1)</script>' );
		$service->create_from_template( 'contact' );
		$list = $this->render( $this->plugin()->get( FormsPage::class ) );
		$this->assertStringContainsString( '[form_captain id=', $list );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $list );
		$this->assertStringContainsString( 'Export JSON', $list );
		$_GET['form'] = (string) $id;
		$editor       = $this->render( $this->plugin()->get( EditorPage::class ) );
		$this->assertStringContainsString( 'id="form-captain-editor"', $editor );
		$_GET['status'] = 'archived';
		$this->assertStringContainsString( 'No forms match', $this->render( $this->plugin()->get( FormsPage::class ) ) );
	}

	public function test_list_counts_with_grouped_queries_and_full_form_dropdowns(): void {
		global $wpdb;
		$this->as_admin();
		$this->empty_tables();
		$repo = $this->plugin()->get( \FormCaptain\Repository\FormRepository::class );
		$form = $this->create_published_form();
		foreach ( array( 'new', 'read', 'spam', 'trash' ) as $status ) {
			$this->make_entry( $form, array(), array( 'status' => $status ) );
		}
		$service = $this->plugin()->get( FormService::class );
		for ( $i = 0; $i < 6; $i++ ) {
			$service->create_blank( 'Draft ' . $i );
		}
		$archived = $service->create_blank( 'Zz archived' );
		$repo->set_status( $archived, 'archived' );

		$this->assertSame( array( 'draft' => 6, 'published' => 1, 'paused' => 0, 'archived' => 1 ), $repo->status_counts() );
		$this->assertSame( array( (int) $form['id'] => array( 'new' => 1, 'read' => 1, 'spam' => 1, 'trash' => 1 ) ), self::sorted( $repo->entry_status_counts() ) );
		$titles = $repo->titles();
		$this->assertCount( 8, $titles );
		$this->assertSame( 'Zz archived', end( $titles )['title'], 'archived forms last' );
		$this->assertSame( array( 'id', 'title', 'status' ), array_keys( $titles[0] ), 'no JSON columns' );

		$before = $wpdb->num_queries;
		$list   = $this->render( $this->plugin()->get( FormsPage::class ) );
		$used   = $wpdb->num_queries - $before;
		$this->assertMatchesRegularExpression( '/All <span class="count">\(7\)/', $list );
		$this->assertMatchesRegularExpression( '/Drafts <span class="count">\(6\)/', $list );
		$this->assertMatchesRegularExpression( '/Archived <span class="count">\(1\)/', $list );
		$this->assertStringContainsString( 'all 4 entries permanently', $list, 'delete action counts trash and spam too' );
		$this->assertLessThan( 15, $used, 'no queries per row or per view' );
	}

	/** @param array<int,array<string,int>> $counts */
	private static function sorted( array $counts ): array {
		foreach ( $counts as &$by_status ) {
			ksort( $by_status );
		}
		return $counts;
	}

	public function test_pages_refuse_editor_role(): void {
		$this->as_role( 'editor' );
		$this->expectException( \WPDieException::class );
		$this->plugin()->get( FormsPage::class )->render();
	}
}
