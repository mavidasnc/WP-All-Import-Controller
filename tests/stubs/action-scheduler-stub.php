<?php
/**
 * Stub minimale di Action Scheduler per i test della fase di pulizia.
 *
 * Il negozio (store) tiene una coda di ID per gruppo; il runner registra le azioni eseguite.
 */
declare( strict_types=1 );

if ( ! class_exists( 'ActionScheduler' ) ) {
	/**
	 * Facciata statica come quella reale: store() e runner().
	 */
	class ActionScheduler { // phpcs:ignore
		/** @var MvdTestAsStore|null */
		public static $store = null;
		/** @var MvdTestAsRunner|null */
		public static $runner = null;

		/** @return MvdTestAsStore */
		public static function store() {
			return self::$store;
		}

		/** @return MvdTestAsRunner */
		public static function runner() {
			return self::$runner;
		}
	}

	/**
	 * Claim con la lista di ID prenotati.
	 */
	class MvdTestAsClaim { // phpcs:ignore
		/** @param int[] $ids ID prenotati. */
		public function __construct( public array $ids ) {}

		/** @return int[] */
		public function get_actions(): array {
			return $this->ids;
		}
	}

	/**
	 * Store con una coda di ID per gruppo.
	 */
	class MvdTestAsStore { // phpcs:ignore
		/** @var array<string, int[]> Azioni in coda per gruppo. */
		public array $queue = [];
		/** @var int Claim rilasciati. */
		public int $released = 0;

		/**
		 * Prenota fino a $max azioni del gruppo, togliendole dalla coda.
		 *
		 * @param int    $max         Massimo di azioni.
		 * @param mixed  $before_date Ignorato.
		 * @param array  $hooks       Ignorato.
		 * @param string $group       Gruppo.
		 * @return MvdTestAsClaim
		 */
		public function stake_claim( $max = 10, $before_date = null, $hooks = [], $group = '' ): MvdTestAsClaim {
			$ids                   = array_slice( $this->queue[ $group ] ?? [], 0, $max );
			$this->queue[ $group ] = array_slice( $this->queue[ $group ] ?? [], $max );
			return new MvdTestAsClaim( $ids );
		}

		/** @param MvdTestAsClaim $claim Claim da rilasciare. */
		public function release_claim( $claim ): void {
			++$this->released;
		}
	}

	/**
	 * Runner che registra le azioni eseguite.
	 */
	class MvdTestAsRunner { // phpcs:ignore
		/** @var int[] Azioni eseguite, in ordine. */
		public array $processed = [];

		/**
		 * @param int    $action_id ID azione.
		 * @param string $context   Contesto.
		 */
		public function process_action( $action_id, $context = '' ): void {
			$this->processed[] = (int) $action_id;
		}
	}
}
