<?php
/**
 * Test per la fase di pulizia dopo ogni import (MvdWaiCtrlCleanup e runStep in pulizia).
 */
declare( strict_types=1 );

namespace MvdWaiCtrl\Tests\Unit;

use Brain\Monkey\Functions;

/**
 * Verifica gruppi, esecuzione delle code, decisione e integrazione con runStep().
 */
class CleanupTest extends TestCase {

	/** @var array<string, mixed> Option salvate in memoria (get/update_option). */
	private array $options = [];

	/** @var int Chiamate al loopback (scheduleSelf). */
	private int $loopbacks = 0;

	protected function setUp(): void {
		parent::setUp();
		\ActionScheduler::$store  = new \MvdTestAsStore();
		\ActionScheduler::$runner = new \MvdTestAsRunner();
		$this->options            = [];
		$this->loopbacks          = 0;
	}

	/**
	 * Option in memoria, così le scritture read-modify-write dello stato si vedono nelle letture successive.
	 */
	private function stubOptions( array $state ): void {
		$this->options[ MVD_WAI_CTRL_STATE_OPTION ] = $state;
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $this->options[ $key ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
	}

	/** Stub comuni: tempo, traduzioni, transient del log, loopback contato. */
	private function stubWp( array $cleanup_groups ): void {
		Functions\when( 'current_time' )->justReturn( '2026-12-01 10:00:00' );
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'get_transient' )->justReturn( true );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_generate_password' )->justReturn( 'token' );
		Functions\when( 'admin_url' )->justReturn( 'http://localhost/wp-admin/admin-ajax.php' );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_post' )->alias(
			function () {
				++$this->loopbacks;
				return [ 'response' => [ 'code' => 200 ] ];
			}
		);
		Functions\when( 'apply_filters' )->alias(
			fn( $tag, $value = null ) => 'mvd_wai_ctrl_cleanup_groups' === $tag ? $cleanup_groups : $value
		);
	}

	/** Stato 'running' sull'import di indice $index. */
	private function runningState( int $index, array $extra = [] ): array {
		return array_merge(
			[
				'status'        => 'running',
				'run_id'        => 7,
				'current_index' => $index,
				'step_label'    => 'Passo 1 di 4: Variabili EN (ID: 13)',
				'chain_id'      => '',
			],
			$extra
		);
	}

	private function savedState(): array {
		return $this->options[ MVD_WAI_CTRL_STATE_OPTION ];
	}

	public function test_groups_are_empty_without_filter(): void {
		$this->assertSame( [], \MvdWaiCtrlCleanup::groups( 13 ) );
	}

	public function test_groups_drop_invalid_values_and_duplicates(): void {
		Functions\when( 'apply_filters' )->justReturn( [ 'a', '', 'a', 'b' ] );
		$this->assertSame( [ 'a', 'b' ], \MvdWaiCtrlCleanup::groups( 13 ) );

		Functions\when( 'apply_filters' )->justReturn( false );
		$this->assertSame( [], \MvdWaiCtrlCleanup::groups( 13 ) );
	}

	public function test_decide(): void {
		$this->assertSame( 'done', \MvdWaiCtrlCleanup::decide( 0, 10, 1800 ) );
		$this->assertSame( 'continue', \MvdWaiCtrlCleanup::decide( 3, 10, 1800 ) );
		$this->assertSame( 'timeout', \MvdWaiCtrlCleanup::decide( 3, 1800, 1800 ) );
	}

	public function test_run_batch_processes_whole_group_in_claims(): void {
		Functions\when( 'update_option' )->justReturn( true );
		\ActionScheduler::$store->queue = [ 'g' => [ 1, 2, 3, 4, 5, 6, 7 ] ];

		$done = \MvdWaiCtrlCleanup::runBatch( [ 'g' ], 45 );

		$this->assertSame( 7, $done );
		$this->assertSame( [ 1, 2, 3, 4, 5, 6, 7 ], \ActionScheduler::$runner->processed );
		// Due claim con azioni (5 + 2) e uno vuoto finale, tutti rilasciati.
		$this->assertSame( 3, \ActionScheduler::$store->released );
	}

	public function test_run_batch_without_budget_or_groups_does_nothing(): void {
		\ActionScheduler::$store->queue = [ 'g' => [ 1, 2 ] ];
		$this->assertSame( 0, \MvdWaiCtrlCleanup::runBatch( [ 'g' ], 0 ) );
		$this->assertSame( 0, \MvdWaiCtrlCleanup::runBatch( [], 45 ) );
		$this->assertSame( [], \ActionScheduler::$runner->processed );
	}

	public function test_completed_import_with_pending_actions_enters_cleanup(): void {
		\PMXI_Import_Record::configureStub(
			[ [ 'empty' => false, 'created' => 0, 'updated' => 24, 'skipped' => 0, 'queue_chunk_number' => 0 ] ]
		);
		$this->stubWp( [ 'g' ] );
		$this->stubOptions( $this->runningState( 0 ) );
		Functions\when( 'as_get_scheduled_actions' )->justReturn( [ 11, 12 ] );
		$wpdb = $this->createWpdbMock();
		$wpdb->shouldReceive( 'insert' )->once()->andReturn( 1 ); // passo concluso

		\MvdWaiCtrlRunner::runStep();

		$state = $this->savedState();
		$this->assertTrue( $state['cleanup'] );
		$this->assertSame( 0, $state['current_index'], 'non deve passare al prossimo import' );
		$this->assertSame( 'Pulizia prodotti in corso...', $state['last_message'] );
		$this->assertSame( 1, $this->loopbacks );
	}

	public function test_completed_import_without_pending_actions_advances(): void {
		\PMXI_Import_Record::configureStub(
			[ [ 'empty' => false, 'created' => 0, 'updated' => 24, 'skipped' => 0, 'queue_chunk_number' => 0 ] ]
		);
		$this->stubWp( [ 'g' ] );
		$this->stubOptions( $this->runningState( 0 ) );
		Functions\when( 'as_get_scheduled_actions' )->justReturn( [] );
		$wpdb = $this->createWpdbMock();
		$wpdb->shouldReceive( 'insert' )->once()->andReturn( 1 );

		\MvdWaiCtrlRunner::runStep();

		$state = $this->savedState();
		$this->assertEmpty( $state['cleanup'] );
		$this->assertSame( 1, $state['current_index'] );
	}

	public function test_cleanup_hop_with_actions_left_stays_in_cleanup(): void {
		$this->stubWp( [ 'g' ] );
		$this->stubOptions( $this->runningState( 0, [ 'cleanup' => true, 'cleanup_started_at' => time() ] ) );
		\ActionScheduler::$store->queue = [ 'g' => [ 1, 2 ] ];
		// Dopo il giro resta un'azione (es. il padre rimesso in coda dal tema).
		Functions\when( 'as_get_scheduled_actions' )->justReturn( [ 3 ] );
		$this->createWpdbMock()->shouldReceive( 'insert' )->never();

		\MvdWaiCtrlRunner::runStep();

		$state = $this->savedState();
		$this->assertSame( [ 1, 2 ], \ActionScheduler::$runner->processed );
		$this->assertTrue( $state['cleanup'] );
		$this->assertSame( 0, $state['current_index'] );
		$this->assertSame( 'Pulizia prodotti in corso... (1 in coda)', $state['last_message'] );
		$this->assertSame( 1, $this->loopbacks );
	}

	public function test_cleanup_hop_with_empty_queue_advances_to_next_import(): void {
		$this->stubWp( [ 'g' ] );
		$this->stubOptions( $this->runningState( 0, [ 'cleanup' => true, 'cleanup_started_at' => time(), 'resuming' => true ] ) );
		\ActionScheduler::$store->queue = [ 'g' => [ 1 ] ];
		Functions\when( 'as_get_scheduled_actions' )->justReturn( [] );
		$this->createWpdbMock()->shouldReceive( 'insert' )->never();

		\MvdWaiCtrlRunner::runStep();

		$state = $this->savedState();
		$this->assertFalse( $state['cleanup'] );
		$this->assertFalse( $state['resuming'] );
		$this->assertSame( 1, $state['current_index'] );
		$this->assertSame( 1, $this->loopbacks );
	}

	public function test_cleanup_hop_after_max_duration_moves_on_with_warning(): void {
		$this->stubWp( [ 'g' ] );
		$this->stubOptions( $this->runningState( 0, [ 'cleanup' => true, 'cleanup_started_at' => time() - MVD_WAI_CTRL_CLEANUP_MAX ] ) );
		\ActionScheduler::$store->queue = [ 'g' => [ 1 ] ];
		Functions\when( 'as_get_scheduled_actions' )->justReturn( [ 2, 3 ] );
		$outcome = null;
		$this->createWpdbMock()->shouldReceive( 'insert' )->once()->andReturnUsing(
			function ( $table, $data ) use ( &$outcome ) {
				$outcome = $data['outcome'];
				return 1;
			}
		);

		\MvdWaiCtrlRunner::runStep();

		$this->assertSame( 'warning', $outcome );
		$this->assertSame( 1, $this->savedState()['current_index'] );
		$this->assertFalse( $this->savedState()['cleanup'] );
	}

	public function test_cleanup_hop_on_last_import_closes_chain(): void {
		$this->stubWp( [ 'g' ] );
		$this->stubOptions( $this->runningState( 3, [ 'cleanup' => true, 'cleanup_started_at' => time() ] ) );
		Functions\when( 'as_get_scheduled_actions' )->justReturn( [] );
		$wpdb = $this->createWpdbMock();
		$wpdb->shouldReceive( 'update' )->once()->andReturn( 1 ); // closeRun

		\MvdWaiCtrlRunner::runStep();

		$this->assertSame( 'completed', $this->savedState()['status'] );
		$this->assertSame( 0, $this->loopbacks );
	}
}
