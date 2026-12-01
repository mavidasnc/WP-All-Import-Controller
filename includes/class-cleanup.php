<?php
/**
 * Fase di pulizia dopo ogni import: esegue le azioni Action Scheduler messe in coda
 * a fine import (es. sostituzione varianti del tema) prima di passare all'import successivo.
 *
 * Il plugin non sa cosa fanno quelle azioni: i gruppi da smaltire li indica il sito con il
 * filtro mvd_wai_ctrl_cleanup_groups. Senza filtro la fase non esiste e nulla cambia.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Esecuzione delle code Action Scheduler indicate dal sito, dentro gli hop del controller.
 */
class MvdWaiCtrlCleanup {

	/**
	 * Contesto registrato da Action Scheduler per le azioni eseguite dal controller.
	 *
	 * @var string
	 */
	private const CONTEXT = 'mvd-wai-ctrl';

	/**
	 * Azioni richieste per ogni claim; il tempo concesso si controlla prima di ognuna.
	 *
	 * @var int
	 */
	private const CLAIM_SIZE = 5;

	/**
	 * Restituisce i gruppi Action Scheduler da smaltire dopo un import.
	 *
	 * @param int $import_id ID dell'import appena concluso.
	 * @return string[]      Gruppi validi, senza doppioni (vuoto = nessuna pulizia).
	 */
	public static function groups( int $import_id ): array {
		/**
		 * Filtra i gruppi Action Scheduler che il controller deve smaltire dopo un import,
		 * prima di passare al successivo.
		 *
		 * @param string[] $groups    Gruppi (default nessuno).
		 * @param int      $import_id ID dell'import appena concluso.
		 */
		$groups = apply_filters( 'mvd_wai_ctrl_cleanup_groups', [], $import_id );
		if ( ! is_array( $groups ) ) {
			return [];
		}
		$groups = array_filter( array_map( 'strval', $groups ), static fn( string $g ): bool => '' !== $g );
		return array_values( array_unique( $groups ) );
	}

	/**
	 * Conta le azioni in attesa e già eseguibili nei gruppi indicati.
	 *
	 * @param string[] $groups Gruppi Action Scheduler.
	 * @return int             Numero di azioni pending con data già scaduta (0 senza Action Scheduler).
	 */
	public static function pendingCount( array $groups ): int {
		if ( empty( $groups ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return 0;
		}
		$total = 0;
		foreach ( $groups as $group ) {
			$total += count(
				as_get_scheduled_actions(
					[
						'group'        => $group,
						'status'       => 'pending',
						'date'         => gmdate( 'Y-m-d H:i:s' ),
						'date_compare' => '<=',
						'per_page'     => -1,
					],
					'ids'
				)
			);
		}
		return $total;
	}

	/**
	 * Esegue le azioni in attesa dei gruppi indicati finché non scade il tempo concesso.
	 *
	 * Le azioni vengono prenotate (claim) come fa il runner di Action Scheduler, così un
	 * WP-Cron in parallelo non esegue le stesse azioni. Il tempo si controlla prima di ogni
	 * azione: una richiesta dura al massimo $budget più la durata di un'azione.
	 *
	 * @param string[] $groups Gruppi Action Scheduler.
	 * @param int      $budget Secondi a disposizione.
	 * @return int             Azioni eseguite.
	 */
	public static function runBatch( array $groups, int $budget ): int {
		if ( empty( $groups ) || ! class_exists( 'ActionScheduler' ) ) {
			return 0;
		}
		$start  = time();
		$done   = 0;
		$store  = ActionScheduler::store();
		$runner = ActionScheduler::runner();
		foreach ( $groups as $group ) {
			while ( time() - $start < $budget ) {
				$claim = $store->stake_claim( self::CLAIM_SIZE, null, [], $group );
				$ids   = $claim->get_actions();
				if ( empty( $ids ) ) {
					$store->release_claim( $claim );
					break;
				}
				foreach ( $ids as $action_id ) {
					if ( time() - $start >= $budget ) {
						break;
					}
					// process_action gestisce da sé eccezioni e stato (completata/fallita).
					$runner->process_action( $action_id, self::CONTEXT );
					MvdWaiCtrlState::touchHeartbeat();
					++$done;
				}
				// Libera le azioni prenotate e non eseguite per scadenza del tempo.
				$store->release_claim( $claim );
			}
		}
		return $done;
	}

	/**
	 * Decide come proseguire dopo un giro di pulizia (funzione pura).
	 *
	 * @param int $pending Azioni ancora in attesa.
	 * @param int $elapsed Secondi trascorsi dall'inizio della pulizia di questo import.
	 * @param int $max     Durata massima della pulizia (secondi).
	 * @return string      'done' (coda vuota), 'timeout' (tempo massimo superato) o 'continue'.
	 */
	public static function decide( int $pending, int $elapsed, int $max ): string {
		if ( $pending <= 0 ) {
			return 'done';
		}
		if ( $elapsed >= $max ) {
			return 'timeout';
		}
		return 'continue';
	}
}
