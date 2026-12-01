<?php
/**
 * Gestisce lo stato corrente dell'esecuzione sequenziale.
 *
 * Wrapper sull'option WordPress MVD_WAI_CTRL_STATE_OPTION.
 * L'option ha autoload = 'no' per non gravare sull'object cache globale.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Classe di gestione dello stato di esecuzione.
 */
class MvdWaiCtrlState {

	/**
	 * Option con il timestamp UTC dell'ultimo record salvato dall'import in corso.
	 *
	 * Separata da MVD_WAI_CTRL_STATE_OPTION per non riscrivere l'intero stato a ogni record
	 * (read-modify-write) durante l'esecuzione di un chunk.
	 *
	 * @var string
	 */
	public const HEARTBEAT_OPTION = 'mvd_wai_ctrl_heartbeat';

	/**
	 * Struttura di stato vuota (idle).
	 *
	 * @return array<string, mixed>
	 */
	private static function defaultState(): array {
		return [
			'status'                    => 'idle',
			'run_id'                    => 0,
			'step_current'              => 0,
			'step_total'                => count( MVD_WAI_CTRL_IDS ),
			'step_label'                => '',
			'current_index'             => 0,
			'current_chunk_done'        => 0,
			'current_step_total_chunks' => 0,
			'current_total_records'     => 0,
			'current_step_started_at'   => '',
			'started_at'                => '',
			'updated_at'                => 0,
			'finished_at'               => null,
			'last_message'              => '',
			'resuming'                  => false,  // true → il prossimo runStep salta il reset PMXI counters
			'crash_reason'              => null,   // messaggio popolato da watchdog o shutdown handler
			'current_step_history_log_id' => 0,   // ID del record wp_pmxi_history per lo step corrente
			'chain_id'                  => '',    // identificativo della catena di hop valida (rigenerato a start/resume)
			'auto_resume_count'         => 0,     // riprese automatiche consecutive sulla stessa posizione
			'auto_resume_position'      => '',    // posizione ('indice:record') dell'ultima ripresa automatica
			'cleanup'                   => false, // true → import corrente concluso, si smaltiscono le code di pulizia
			'cleanup_started_at'        => 0,     // unix timestamp UTC di inizio della pulizia dell'import corrente
		];
	}

	/**
	 * Legge lo stato corrente dal database.
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$raw = get_option( MVD_WAI_CTRL_STATE_OPTION, null );
		if ( ! is_array( $raw ) ) {
			return self::defaultState();
		}
		$state = array_merge( self::defaultState(), $raw );

		// Migrazione: converte updated_at da stringa MySQL (formato precedente alla v1.5.1) a unix timestamp UTC.
		if ( isset( $state['updated_at'] ) && is_string( $state['updated_at'] ) && '' !== $state['updated_at'] ) {
			$state['updated_at'] = (int) strtotime( $state['updated_at'] . ' UTC' );
		}

		return $state;
	}

	/**
	 * Salva lo stato nel database.
	 *
	 * @param array<string, mixed> $state Array di stato da persistere.
	 * @return void
	 */
	public static function save( array $state ): void {
		$state['updated_at'] = time();
		update_option( MVD_WAI_CTRL_STATE_OPTION, $state, false );
	}

	/**
	 * Resetta lo stato a idle.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::save( self::defaultState() );
	}

	/**
	 * Verifica se è in corso un'esecuzione.
	 *
	 * @return bool
	 */
	public static function isRunning(): bool {
		return 'running' === self::get()['status'];
	}

	/**
	 * Inizializza lo stato per una nuova esecuzione.
	 *
	 * @param int $run_id ID della riga di log associata a questa esecuzione.
	 * @return void
	 */
	public static function startRun( int $run_id ): void {
		self::save(
			array_merge(
				self::defaultState(),
				[
					'status'                    => 'running',
					'run_id'                    => $run_id,
					'current_index'             => 0,
					'current_chunk_done'        => 0,
					'current_step_total_chunks' => 0,
					'current_total_records'     => 0,
					'current_step_started_at'   => '',
					'started_at'                => current_time( 'mysql' ),
					'finished_at'               => null,
					'chain_id'                  => self::newChainId(),
				]
			)
		);
	}

	/**
	 * Aggiorna lo stato con il passo corrente.
	 *
	 * @param int    $step_index Indice 0-based del passo corrente.
	 * @param string $label      Etichetta human-readable del passo.
	 * @param string $message    Ultimo messaggio di log dal passo.
	 * @return void
	 */
	public static function updateStep( int $step_index, string $label, string $message ): void {
		$state                  = self::get();
		$state['step_current']  = $step_index + 1;
		$state['step_label']    = $label;
		$state['last_message']  = $message;
		self::save( $state );
	}

	/**
	 * Aggiorna il progresso dell'import corrente per la barra di avanzamento.
	 *
	 * queue_chunk_number di PMXI è una posizione crescente (record già processati),
	 * non un countdown. Viene usato direttamente come "fatto" mentre count è il totale.
	 *
	 * @param int $records_done   Record già processati (queue_chunk_number da PMXI, crescente).
	 * @param int $total_records  Totale record dell'import (count da PMXI).
	 * @return void
	 */
	public static function updateChunk( int $records_done, int $total_records ): void {
		$state = self::get();

		$state['current_chunk_done']        = $records_done;
		$state['current_step_total_chunks'] = $total_records;
		$state['current_total_records']     = $total_records;
		self::save( $state );
	}

	/**
	 * Registra il timestamp di inizio del passo corrente, se non già impostato.
	 *
	 * Va chiamato al primo chunk di ogni import per misurare la durata totale dello step,
	 * che può estendersi su molti chunk e molte invocazioni di runStep().
	 *
	 * @return string Timestamp MySQL del momento di inizio (già esistente o appena creato).
	 */
	public static function markStepStart(): string {
		$state = self::get();
		if ( '' === ( $state['current_step_started_at'] ?? '' ) ) {
			$state['current_step_started_at'] = current_time( 'mysql' );
			self::save( $state );
		}
		return (string) $state['current_step_started_at'];
	}

	/**
	 * Avanza al prossimo import nella sequenza.
	 *
	 * Incrementa current_index e resetta i dati di chunk per il nuovo import.
	 * Ritorna false se la chain è terminata (current_index supera l'ultimo).
	 *
	 * @return bool True se esiste un prossimo import, false se la chain è finita.
	 */
	public static function advanceToNextImport(): bool {
		$state      = self::get();
		$next_index = (int) $state['current_index'] + 1;

		if ( $next_index >= count( MVD_WAI_CTRL_IDS ) ) {
			return false;
		}

		$state['current_index']               = $next_index;
		$state['current_chunk_done']          = 0;
		$state['current_step_total_chunks']   = 0;
		$state['current_total_records']       = 0;
		$state['current_step_started_at']     = '';
		$state['current_step_history_log_id'] = 0;
		// Il resume riguarda solo l'import in cui è avvenuto: il successivo deve azzerare i counter PMXI.
		$state['resuming']                    = false;
		$state['cleanup']                     = false;
		$state['cleanup_started_at']          = 0;
		self::save( $state );

		return true;
	}

	/**
	 * Entra nella fase di pulizia dell'import corrente (import già concluso).
	 *
	 * @return void
	 */
	public static function startCleanup(): void {
		$state                       = self::get();
		$state['cleanup']            = true;
		$state['cleanup_started_at'] = time();
		self::save( $state );
	}

	/**
	 * Esce dalla fase di pulizia dell'import corrente.
	 *
	 * @return void
	 */
	public static function endCleanup(): void {
		$state                       = self::get();
		$state['cleanup']            = false;
		$state['cleanup_started_at'] = 0;
		self::save( $state );
	}

	/**
	 * Imposta lo stato finale dell'esecuzione (completed o error).
	 *
	 * @param string $status     'completed' o 'error'.
	 * @param string $message    Messaggio finale opzionale.
	 * @return void
	 */
	public static function finishRun( string $status, string $message = '' ): void {
		$state                = self::get();
		$state['status']      = $status;
		$state['finished_at'] = current_time( 'mysql' );
		if ( $message ) {
			$state['last_message'] = $message;
		}
		self::save( $state );
	}

	/**
	 * Segna il run come interrotto in modo inatteso (da watchdog o shutdown handler).
	 *
	 * @param string $reason Descrizione dell'interruzione.
	 * @return void
	 */
	public static function markCrashed( string $reason ): void {
		$state                 = self::get();
		$state['status']       = 'error';
		$state['last_message'] = $reason;
		$state['crash_reason'] = $reason;
		$state['finished_at']  = current_time( 'mysql' );
		self::save( $state );
	}

	/**
	 * Salva l'ID del record wp_pmxi_history associato allo step corrente.
	 *
	 * Va chiamato al primo chunk di ogni import, subito dopo aver creato
	 * il record PMXI_History_Record. L'ID viene riletto a ogni chunk
	 * successivo tramite getStepHistoryLogId().
	 *
	 * @param int $id ID del record PMXI_History_Record appena creato.
	 * @return void
	 */
	public static function setStepHistoryLogId( int $id ): void {
		$state                                = self::get();
		$state['current_step_history_log_id'] = $id;
		self::save( $state );
	}

	/**
	 * Restituisce l'ID del record wp_pmxi_history per lo step corrente.
	 *
	 * Ritorna 0 se non è ancora stato creato (primo chunk non ancora eseguito).
	 *
	 * @return int ID del record PMXI_History_Record, oppure 0.
	 */
	public static function getStepHistoryLogId(): int {
		return (int) ( self::get()['current_step_history_log_id'] ?? 0 );
	}

	/**
	 * Azzera il flag resuming dopo il primo hop di una ripresa.
	 *
	 * @return void
	 */
	public static function clearResuming(): void {
		$state = self::get();
		if ( empty( $state['resuming'] ) ) {
			return;
		}
		$state['resuming'] = false;
		self::save( $state );
	}

	/**
	 * Prepara lo stato per riprendere un run interrotto dal punto corrente.
	 *
	 * Imposta resuming=true in modo che il prossimo runStep salti il reset
	 * dei counter PMXI, consentendo la ripresa dal queue_chunk_number salvato.
	 *
	 * @param string $message Messaggio da mostrare come ultimo messaggio ('' = invariato).
	 * @return void
	 */
	public static function markResumeRequested( string $message = '' ): void {
		$state                 = self::get();
		if ( '' !== $message ) {
			$state['last_message'] = $message;
		}
		$state['status']       = 'running';
		$state['resuming']     = true;
		$state['crash_reason'] = null;
		$state['finished_at']  = null;
		// Nuova catena: eventuali hop della catena precedente ancora in volo verranno scartati.
		$state['chain_id']     = self::newChainId();
		self::save( $state );
	}

	/**
	 * Registra un tentativo di ripresa automatica e ne restituisce il numero progressivo.
	 *
	 * Il conteggio riparte da 1 se la posizione è cambiata rispetto all'ultima ripresa
	 * automatica (la catena ha fatto progressi nel frattempo).
	 *
	 * @param string $position Posizione corrente nel formato 'indice_import:record_elaborati'.
	 * @return int             Numero del tentativo (1 = primo tentativo su questa posizione).
	 */
	public static function nextAutoResumeAttempt( string $position ): int {
		$state = self::get();
		$count = ( $position === (string) $state['auto_resume_position'] ) ? (int) $state['auto_resume_count'] + 1 : 1;

		$state['auto_resume_count']    = $count;
		$state['auto_resume_position'] = $position;
		self::save( $state );

		return $count;
	}

	/**
	 * Azzera il contatore delle riprese automatiche (es. dopo una ripresa manuale).
	 *
	 * @return void
	 */
	public static function resetAutoResume(): void {
		$state                         = self::get();
		$state['auto_resume_count']    = 0;
		$state['auto_resume_position'] = '';
		self::save( $state );
	}

	/**
	 * Svuota la cache in memoria delle option del controller, per rileggerle dal database.
	 *
	 * Serve quando un'altra richiesta può averle modificate durante quella corrente
	 * (es. watchdog che rilegge lo stato dopo aver preso il lock di controllo).
	 *
	 * @return void
	 */
	public static function flushCache(): void {
		wp_cache_delete( MVD_WAI_CTRL_STATE_OPTION, 'options' );
		wp_cache_delete( self::HEARTBEAT_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Genera un nuovo identificativo di catena.
	 *
	 * @return string Stringa casuale di 20 caratteri alfanumerici.
	 */
	private static function newChainId(): string {
		return wp_generate_password( 20, false );
	}

	/**
	 * Restituisce l'identificativo della catena valida.
	 *
	 * @return string chain_id corrente ('' per stati creati da versioni precedenti alla 1.6.0).
	 */
	public static function getChainId(): string {
		return (string) ( self::get()['chain_id'] ?? '' );
	}

	/**
	 * Verifica che un hop appartenga alla catena valida.
	 *
	 * Uno stato senza chain_id (run avviato con una versione precedente) accetta qualsiasi hop,
	 * così un aggiornamento del plugin non interrompe la catena in corso.
	 *
	 * @phpstan-impure Lo stato può cambiare durante un chunk (Reset/Resume da un'altra richiesta).
	 *
	 * @param string $chain_id Identificativo ricevuto dal loopback o dall'evento cron.
	 * @return bool            True se l'hop può procedere.
	 */
	public static function isCurrentChain( string $chain_id ): bool {
		$current = self::getChainId();
		return '' === $current || hash_equals( $current, $chain_id );
	}

	/**
	 * Registra l'attività dell'import in corso (heartbeat leggero, solo timestamp).
	 *
	 * @return void
	 */
	public static function touchHeartbeat(): void {
		update_option( self::HEARTBEAT_OPTION, time(), false );
	}

	/**
	 * Restituisce il timestamp UTC dell'ultima attività nota del run.
	 *
	 * È il più recente tra updated_at (ultima scrittura dello stato) e l'heartbeat
	 * scritto durante l'elaborazione dei record.
	 *
	 * @param array<string, mixed>|null $state Stato già letto (null = lo legge).
	 * @return int                           Unix timestamp UTC (0 se mai aggiornato).
	 */
	public static function lastActivity( ?array $state = null ): int {
		$state = $state ?? self::get();
		return max( (int) ( $state['updated_at'] ?? 0 ), (int) get_option( self::HEARTBEAT_OPTION, 0 ) );
	}
}
