<?php
/**
 * Database access for invoices and attempts.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Invoice;

use LTTech\EinvoiceMatbao\Monitoring\Monitor;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- custom tables (ADR 0002); status rows must never be served from a cache.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- every $sql is a fixed template with placeholders, bound inside the traced closure.

/**
 * Reads and writes the invoice and attempt tables. Reservation and claiming rely on single
 * atomic statements (`INSERT IGNORE` against `UNIQUE(order_id)`, conditional `UPDATE`), so two
 * hooks or two queue runners for the same order cannot both win.
 */
final class InvoiceRepository {

	/** `from` of a status log when the caller does not know the previous status. */
	private const UNKNOWN_STATUS = 'unknown';

	/** Option name prefix of the per-invoice draft update lock (claim_update()). */
	private const UPDATE_LOCK_PREFIX = 'einvoice_matbao_update_lock_';

	/** An update lock older than this belongs to a runner that died. */
	private const UPDATE_LOCK_SECONDS = 5 * MINUTE_IN_SECONDS;

	/**
	 * Values (`<unix time>:<token>`) of the update locks this instance holds, by invoice row ID.
	 *
	 * @var array<int, string>
	 */
	private array $update_locks = array();

	/** Columns holding what was read from Mat Bao; cleared when the invoice gets another Mat Bao invoice ID. */
	private const MATBAO_STATUS_COLUMNS = array(
		'matbao_status',
		'matbao_status_name',
		'invoice_number',
		'tax_authority_code',
		'matbao_invoice_type',
		'tax_note',
		'lookup_code',
		'matbao_synced_at',
		'matbao_checked_at',
	);

	/**
	 * Inserts the invoice row of an order unless one already exists.
	 *
	 * @param int    $order_id   WooCommerce order ID.
	 * @param string $reference  `MTChieu`.
	 * @param string $buyer_name `NMua_Ten` snapshot.
	 * @param string $status     Initial InvoiceStatus.
	 * @param string $reason     Status reason, or empty.
	 * @return bool Whether this call inserted the row.
	 */
	public function reserve( int $order_id, string $reference, string $buyer_name, string $status, string $reason = '' ): bool {
		global $wpdb;

		$now = current_time( 'mysql', true );

		$sql      = 'INSERT IGNORE INTO %i (order_id, reference, status, status_reason, buyer_name, created_at, updated_at) VALUES (%d, %s, %s, %s, %s, %s, %s)';
		$inserted = $this->traced(
			$sql,
			array( Schema::invoice_table() ),
			fn(): mixed => $wpdb->query( $wpdb->prepare( $sql, Schema::invoice_table(), $order_id, $reference, $status, $reason, $buyer_name, $now, $now ) )
		);

		return 1 === $inserted;
	}

	/**
	 * Moves an invoice from one status to another only if it is still in the expected status.
	 *
	 * @param int    $invoice_id Invoice row ID.
	 * @param string $from       Expected current status.
	 * @param string $to         New status.
	 * @return bool Whether this call made the change.
	 */
	public function claim( int $invoice_id, string $from, string $to ): bool {
		global $wpdb;

		$sql     = 'UPDATE %i SET status = %s, updated_at = %s WHERE id = %d AND status = %s';
		$updated = $this->traced(
			$sql,
			array( Schema::invoice_table() ),
			fn(): mixed => $wpdb->query( $wpdb->prepare( $sql, Schema::invoice_table(), $to, current_time( 'mysql', true ), $invoice_id, $from ) )
		);

		return $this->changed( 1 === $updated, $invoice_id, $from, $to );
	}

	/**
	 * Moves an invoice to another status only if neither its status nor `updated_at` changed since
	 * it was read, so the recovery sweep cannot take back a row another runner has just claimed.
	 *
	 * @param InvoiceRecord $invoice Invoice as read.
	 * @param string        $to      New status.
	 * @return bool Whether this call made the change.
	 */
	public function claim_unchanged( InvoiceRecord $invoice, string $to ): bool {
		global $wpdb;

		$sql     = 'UPDATE %i SET status = %s, updated_at = %s WHERE id = %d AND status = %s AND updated_at = %s';
		$updated = $this->traced(
			$sql,
			array( Schema::invoice_table() ),
			fn(): mixed => $wpdb->query( $wpdb->prepare( $sql, Schema::invoice_table(), $to, current_time( 'mysql', true ), $invoice->id, $invoice->status, $invoice->updated_at ) )
		);

		return $this->changed( 1 === $updated, $invoice->id, $invoice->status, $to );
	}

	/**
	 * Moves an invoice from a stopped or final status back to `pending` and starts a new retry
	 * cycle: attempts before this call no longer count as tries, but still decide whether the
	 * next run looks the invoice up first.
	 *
	 * @param int    $invoice_id Invoice row ID.
	 * @param string $from       Expected current status.
	 * @return bool Whether this call made the change.
	 */
	public function restart( int $invoice_id, string $from ): bool {
		global $wpdb;

		$sql     = 'UPDATE %i SET status = %s, error_code = %s, error_kind = %s, retry_cycle_start = (SELECT COALESCE(MAX(id), 0) + 1 FROM %i WHERE invoice_id = %d), alert_cycle = alert_cycle + 1, updated_at = %s WHERE id = %d AND status = %s';
		$updated = $this->traced(
			$sql,
			array( Schema::invoice_table(), Schema::attempt_table() ),
			fn(): mixed => $wpdb->query(
				$wpdb->prepare(
					$sql,
					Schema::invoice_table(),
					InvoiceStatus::PENDING,
					'',
					'',
					Schema::attempt_table(),
					$invoice_id,
					current_time( 'mysql', true ),
					$invoice_id,
					$from
				)
			)
		);

		return $this->changed( 1 === $updated, $invoice_id, $from, InvoiceStatus::PENDING );
	}

	/**
	 * Sets the status and reason of an invoice and clears any recorded error.
	 *
	 * @param int                  $invoice_id Invoice row ID.
	 * @param string               $status     InvoiceStatus.
	 * @param string               $reason     Reason, or empty.
	 * @param array<string, mixed> $fields     Other columns to set.
	 * @param string|null          $from       Status the caller holds the row in (e.g. `sending` after its claim),
	 *                                         for the status log only; null logs `unknown`. Never read back.
	 */
	public function update_status( int $invoice_id, string $status, string $reason = '', array $fields = array(), ?string $from = null ): void {
		global $wpdb;

		// A new Mat Bao invoice ID (a recreated draft) starts a fresh Mat Bao status.
		$reset = array_key_exists( 'matbao_invoice_id', $fields ) ? array_fill_keys( self::MATBAO_STATUS_COLUMNS, null ) : array();

		$updated = $this->update_by_id(
			Schema::invoice_table(),
			array_merge(
				array(
					'error_code' => '',
					'error_kind' => '',
				),
				$reset,
				$fields,
				array(
					'status'        => $status,
					'status_reason' => $reason,
					'updated_at'    => current_time( 'mysql', true ),
				)
			),
			$invoice_id
		);

		// The UPDATE is unconditional, so a successful write is the transition; affected rows may be
		// 0 when the row already had these values within the same second.
		$error_code = $fields['error_code'] ?? '';
		$this->changed( false !== $updated, $invoice_id, $from ?? self::UNKNOWN_STATUS, $status, is_string( $error_code ) ? $error_code : '' );
	}

	/**
	 * Stores the template a create call is about to be sent with, without touching the status,
	 * so a later lookup by `MTChieu` uses the same template.
	 *
	 * @param int    $invoice_id Invoice row ID.
	 * @param string $form       `KHMSHDon`.
	 * @param string $series     `KHHDon`.
	 */
	public function remember_template( int $invoice_id, string $form, string $series ): void {
		$this->update_by_id(
			Schema::invoice_table(),
			array(
				'template_form'   => $form,
				'template_series' => $series,
			),
			$invoice_id
		);
	}

	/**
	 * Stores the order state a create call is about to be sent with.
	 *
	 * @param int    $invoice_id Invoice row ID.
	 * @param string $state      OrderState::encode().
	 */
	public function remember_order_state( int $invoice_id, string $state ): void {
		$this->update_by_id( Schema::invoice_table(), array( 'order_state' => $state ), $invoice_id );
	}

	/**
	 * Replaces the stored order state only if it is still the one that was read, so of several
	 * saves or requests noticing the same change exactly one wins. Optionally records the change
	 * as a warning on the row without touching its status, and starts a new alert cycle so the
	 * change alerts although the error code did not change.
	 *
	 * @param int                   $invoice_id Invoice row ID.
	 * @param string                $expected   State as read.
	 * @param string                $state      New state.
	 * @param InvoiceErrorCode|null $warning    Warning to store as the error, or null to leave the error alone.
	 * @param string                $reason     Reason of the warning.
	 * @return bool Whether this call made the change.
	 */
	public function replace_order_state( int $invoice_id, string $expected, string $state, ?InvoiceErrorCode $warning = null, string $reason = '' ): bool {
		global $wpdb;

		if ( null === $warning ) {
			$sql     = 'UPDATE %i SET order_state = %s WHERE id = %d AND order_state = %s';
			$updated = $this->traced(
				$sql,
				array( Schema::invoice_table() ),
				fn(): mixed => $wpdb->query( $wpdb->prepare( $sql, Schema::invoice_table(), $state, $invoice_id, $expected ) )
			);
		} else {
			$sql     = 'UPDATE %i SET order_state = %s, error_code = %s, error_kind = %s, status_reason = %s, alert_cycle = alert_cycle + 1, updated_at = %s WHERE id = %d AND order_state = %s';
			$updated = $this->traced(
				$sql,
				array( Schema::invoice_table() ),
				fn(): mixed => $wpdb->query(
					$wpdb->prepare(
						$sql,
						Schema::invoice_table(),
						$state,
						$warning->value,
						$warning->kind()->value,
						$reason,
						current_time( 'mysql', true ),
						$invoice_id,
						$expected
					)
				)
			);
		}

		return 1 === $updated;
	}

	/**
	 * Takes the update lock of an invoice: a row in the options table, inserted with `INSERT IGNORE`
	 * so of two concurrent callers exactly one wins. Its value is `<unix time>:<owner token>`; the
	 * token stays on this instance so release_update() only removes a lock this instance holds.
	 *
	 * A lock older than UPDATE_LOCK_SECONDS belongs to a runner that died; it is removed with a
	 * conditional `DELETE` and taken again. Only once this call holds the new lock are the attempts
	 * the dead runner left open closed as `abandoned`: a runner that took the lock in between owns
	 * its open attempt, and losing the second insert closes nothing.
	 *
	 * @param int $invoice_id Invoice row ID.
	 * @return bool Whether this call holds the lock.
	 */
	public function claim_update( int $invoice_id ): bool {
		if ( $this->insert_update_lock( $invoice_id ) ) {
			return true;
		}
		if ( ! $this->remove_stale_update_lock( $invoice_id ) || ! $this->insert_update_lock( $invoice_id ) ) {
			return false;
		}

		foreach ( $this->attempts( $invoice_id ) as $attempt ) {
			if ( null === $attempt['outcome'] ) {
				$this->finish_attempt( (int) $attempt['id'], 'abandoned', null, null, null, __( 'Lần cập nhật nháp dừng giữa chừng.', 'einvoice-matbao' ) );
			}
		}

		return true;
	}

	/**
	 * Releases the update lock of an invoice, only when it is still the one this instance took: a
	 * runner that overran the stale window must not remove the lock of the runner that took over.
	 *
	 * @param int $invoice_id Invoice row ID.
	 */
	public function release_update( int $invoice_id ): void {
		global $wpdb;

		$value = $this->update_locks[ $invoice_id ] ?? null;
		if ( null === $value ) {
			return;
		}
		unset( $this->update_locks[ $invoice_id ] );

		$sql = 'DELETE FROM %i WHERE option_name = %s AND option_value = %s';
		$this->traced( $sql, array( $wpdb->options ), fn(): mixed => $wpdb->query( $wpdb->prepare( $sql, $wpdb->options, self::update_lock_name( $invoice_id ), $value ) ) );
	}

	/**
	 * Records a warning on a row without touching its status, and starts a new alert cycle so every
	 * occurrence alerts, even with the same code as before.
	 *
	 * @param int              $invoice_id Invoice row ID.
	 * @param InvoiceErrorCode $code       Warning.
	 * @param string           $reason     Vietnamese reason, without secrets or personal data.
	 */
	public function record_warning( int $invoice_id, InvoiceErrorCode $code, string $reason ): void {
		global $wpdb;

		$sql = 'UPDATE %i SET error_code = %s, error_kind = %s, status_reason = %s, alert_cycle = alert_cycle + 1, updated_at = %s WHERE id = %d';
		$this->traced(
			$sql,
			array( Schema::invoice_table() ),
			fn(): mixed => $wpdb->query( $wpdb->prepare( $sql, Schema::invoice_table(), $code->value, $code->kind()->value, $reason, current_time( 'mysql', true ), $invoice_id ) )
		);
		Monitor::log(
			'info',
			'invoice warning recorded',
			array(
				'invoice.id' => $invoice_id,
				'error_code' => $code->value,
			)
		);
	}

	/**
	 * Inserts the update lock row unless it exists.
	 *
	 * @param int $invoice_id Invoice row ID.
	 * @return bool Whether this call inserted it.
	 * @phpstan-impure Writes the lock row; a second call may answer differently.
	 */
	private function insert_update_lock( int $invoice_id ): bool {
		global $wpdb;

		$value    = time() . ':' . wp_generate_password( 12, false );
		$sql      = 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)';
		$inserted = $this->traced(
			$sql,
			array( $wpdb->options ),
			fn(): mixed => $wpdb->query( $wpdb->prepare( $sql, $wpdb->options, self::update_lock_name( $invoice_id ), $value, 'no' ) )
		);
		if ( 1 !== $inserted ) {
			return false;
		}

		$this->update_locks[ $invoice_id ] = $value;

		return true;
	}

	/**
	 * Removes the update lock row only when it is older than UPDATE_LOCK_SECONDS.
	 *
	 * @param int $invoice_id Invoice row ID.
	 * @return bool Whether this call removed a stale lock.
	 * @phpstan-impure Deletes the lock row.
	 */
	private function remove_stale_update_lock( int $invoice_id ): bool {
		global $wpdb;

		// The value is `<unix time>:<token>`; only the timestamp part is compared, as a number.
		$sql     = "DELETE FROM %i WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) < %d";
		$deleted = $this->traced(
			$sql,
			array( $wpdb->options ),
			fn(): mixed => $wpdb->query( $wpdb->prepare( $sql, $wpdb->options, self::update_lock_name( $invoice_id ), time() - self::UPDATE_LOCK_SECONDS ) )
		);

		return 1 === $deleted;
	}

	/**
	 * Option name of the update lock of an invoice.
	 *
	 * @param int $invoice_id Invoice row ID.
	 */
	private static function update_lock_name( int $invoice_id ): string {
		return self::UPDATE_LOCK_PREFIX . $invoice_id;
	}

	/**
	 * Whether an earlier attempt may have reached Mat Bao: any attempt other than `not_sent`.
	 *
	 * @param InvoiceRecord $invoice Invoice.
	 */
	public function may_have_been_created( InvoiceRecord $invoice ): bool {
		foreach ( $this->attempts( $invoice->id ) as $attempt ) {
			if ( 'not_sent' !== $attempt['outcome'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Records why an invoice was not created: the code, its kind, the status of that kind and the
	 * Vietnamese reason.
	 *
	 * @param int              $invoice_id Invoice row ID.
	 * @param InvoiceErrorCode $code       Error code.
	 * @param string           $reason     Vietnamese reason, without secrets or personal data.
	 * @param string|null      $status     InvoiceStatus instead of the one of the code's kind, e.g. `pending`
	 *                                     while a retry waits or `needs_attention` once retries are used up.
	 * @param string|null      $from       Status the caller holds the row in, for the status log only.
	 */
	public function record_error( int $invoice_id, InvoiceErrorCode $code, string $reason, ?string $status = null, ?string $from = null ): void {
		$this->update_status(
			$invoice_id,
			$status ?? $code->kind()->status(),
			$reason,
			array(
				'error_code' => $code->value,
				'error_kind' => $code->kind()->value,
			),
			$from
		);
	}

	/**
	 * The invoice of an order, or null.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public function find_by_order( int $order_id ): ?InvoiceRecord {
		global $wpdb;

		$sql = 'SELECT * FROM %i WHERE order_id = %d';
		$row = $this->traced( $sql, array( Schema::invoice_table() ), fn(): mixed => $wpdb->get_row( $wpdb->prepare( $sql, Schema::invoice_table(), $order_id ), ARRAY_A ) );

		return is_array( $row ) ? InvoiceRecord::from_row( $row ) : null;
	}

	/**
	 * One invoice by row ID.
	 *
	 * @param int $invoice_id Invoice row ID.
	 */
	public function find( int $invoice_id ): ?InvoiceRecord {
		global $wpdb;

		$sql = 'SELECT * FROM %i WHERE id = %d';
		$row = $this->traced( $sql, array( Schema::invoice_table() ), fn(): mixed => $wpdb->get_row( $wpdb->prepare( $sql, Schema::invoice_table(), $invoice_id ), ARRAY_A ) );

		return is_array( $row ) ? InvoiceRecord::from_row( $row ) : null;
	}

	/**
	 * A page of invoices, newest first.
	 *
	 * @param string[] $statuses InvoiceStatus values to keep; empty keeps all.
	 * @param string   $search   Order ID, or the start of `MTChieu` (a prefix match can use its index); empty keeps all.
	 * @param int      $limit    Page size.
	 * @param int      $offset   Rows to skip.
	 * @return array{items: list<InvoiceRecord>, total: int}
	 */
	public function search( array $statuses, string $search, int $limit, int $offset ): array {
		global $wpdb;

		$where  = array();
		$params = array( Schema::invoice_table() );
		if ( array() !== $statuses ) {
			$where[] = 'status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$params  = array_merge( $params, $statuses );
		}
		if ( '' !== $search ) {
			$where[]  = '(order_id = %d OR reference LIKE %s)';
			$params[] = ctype_digit( $search ) ? (int) $search : 0;
			$params[] = $wpdb->esc_like( $search ) . '%';
		}
		$clause = array() === $where ? '' : ' WHERE ' . implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $clause only holds fixed fragments with placeholders.
		$count_sql = 'SELECT COUNT(*) FROM %i' . $clause;
		$page_sql  = 'SELECT * FROM %i' . $clause . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		$total     = (int) $this->traced( $count_sql, array( Schema::invoice_table() ), fn(): mixed => $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) );
		$rows      = $this->traced( $page_sql, array( Schema::invoice_table() ), fn(): mixed => $wpdb->get_results( $wpdb->prepare( $page_sql, array_merge( $params, array( $limit, $offset ) ) ), ARRAY_A ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array(
			'items' => is_array( $rows ) ? array_values( array_map( array( InvoiceRecord::class, 'from_row' ), $rows ) ) : array(),
			'total' => $total,
		);
	}

	/**
	 * Invoices in a status that have not changed for a while.
	 *
	 * @param string $status        InvoiceStatus.
	 * @param int    $older_than    Minimum age of the last change, in seconds.
	 * @return list<InvoiceRecord>
	 */
	public function unchanged_for( string $status, int $older_than ): array {
		global $wpdb;

		$sql  = 'SELECT * FROM %i WHERE status = %s AND updated_at < %s ORDER BY id LIMIT 100';
		$rows = $this->traced(
			$sql,
			array( Schema::invoice_table() ),
			fn(): mixed => $wpdb->get_results( $wpdb->prepare( $sql, Schema::invoice_table(), $status, gmdate( 'Y-m-d H:i:s', time() - $older_than ) ), ARRAY_A )
		);

		return is_array( $rows ) ? array_values( array_map( array( InvoiceRecord::class, 'from_row' ), $rows ) ) : array();
	}

	/**
	 * Invoices whose Mat Bao status the sync should look up: `draft_created` with a Mat Bao invoice ID
	 * and template, not yet in a final Mat Bao status, dated (or created) on or after `$since_date`.
	 * Never-checked invoices come first, then the one checked longest ago.
	 *
	 * @param int    $limit      Maximum number of invoices.
	 * @param string $since_date `Y-m-d`; older invoices are not synced.
	 * @return list<InvoiceRecord>
	 */
	public function due_for_status_sync( int $limit, string $since_date ): array {
		global $wpdb;

		$final  = MatbaoStatus::FINAL_VALUES;
		$params = array_merge(
			array( Schema::invoice_table(), InvoiceStatus::DRAFT_CREATED ),
			$final,
			array( $since_date, $limit )
		);

		$sql  = self::status_sync_sql( count( $final ) );
		$rows = $this->traced( $sql, array( Schema::invoice_table() ), fn(): mixed => $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ) );

		return is_array( $rows ) ? array_values( array_map( array( InvoiceRecord::class, 'from_row' ), $rows ) ) : array();
	}

	/**
	 * Stores what a lookup read, only while the row is still the one that was read: still
	 * `draft_created`, with the same Mat Bao invoice ID and Mat Bao status. A result read before the
	 * draft was recreated or another run recorded it therefore changes nothing.
	 *
	 * A new abnormal status also stores its warning (`error_code`, kind, reason) and starts a new
	 * alert cycle; the same abnormal status again leaves the warning alone; a status that is not
	 * abnormal clears the error only when it is a Mat Bao status warning, never an order warning.
	 * The caller alerts only when the result is WRITTEN for a new abnormal status.
	 *
	 * @param InvoiceRecord  $read   Invoice as read before the lookup.
	 * @param MatbaoSnapshot $snapshot Lookup result.
	 * @param string         $reason Vietnamese reason stored with a new warning.
	 */
	public function record_matbao_status( InvoiceRecord $read, MatbaoSnapshot $snapshot, string $reason = '' ): RecordResult {
		global $wpdb;

		$now    = current_time( 'mysql', true );
		$sets   = array();
		$params = array( Schema::invoice_table() );

		foreach ( array(
			'matbao_status'       => array( $snapshot->status, '%d' ),
			'matbao_status_name'  => array( $snapshot->status_name, '%s' ),
			'invoice_number'      => array( $snapshot->invoice_number, '%d' ),
			'tax_authority_code'  => array( $snapshot->tax_authority_code, '%s' ),
			'matbao_invoice_type' => array( $snapshot->invoice_type, '%d' ),
			'tax_note'            => array( $snapshot->tax_note, '%s' ),
			'lookup_code'         => array( $snapshot->lookup_code, '%s' ),
		) as $column => $pair ) {
			if ( null === $pair[0] ) {
				$sets[] = $column . ' = NULL';
			} else {
				$sets[]   = $column . ' = ' . $pair[1];
				$params[] = $pair[0];
			}
		}
		$sets[]   = 'matbao_synced_at = %s';
		$sets[]   = 'matbao_checked_at = %s';
		$params[] = $now;
		$params[] = $now;

		$alert   = null === $snapshot->status ? null : MatbaoStatus::tryFrom( $snapshot->status )?->alert_code();
		$changed = $snapshot->status !== $read->matbao_status;
		if ( null !== $alert && $changed ) {
			array_push( $sets, 'error_code = %s', 'error_kind = %s', 'status_reason = %s', 'alert_cycle = alert_cycle + 1', 'updated_at = %s' );
			array_push( $params, $alert->value, $alert->kind()->value, $reason, $now );
		} elseif ( null === $alert ) {
			// MySQL assigns left to right: error_code is last so the other two still see the old code.
			$warnings = "'" . implode( "','", self::matbao_warning_codes() ) . "'";
			foreach ( array( 'status_reason', 'error_kind', 'error_code' ) as $column ) {
				$sets[] = "{$column} = CASE WHEN error_code IN ({$warnings}) THEN '' ELSE {$column} END";
			}
		}

		$guard = null === $read->matbao_status ? 'matbao_status IS NULL' : 'matbao_status = %d';
		array_push( $params, $read->id, InvoiceStatus::DRAFT_CREATED, (string) $read->matbao_invoice_id );
		if ( null !== $read->matbao_status ) {
			$params[] = $read->matbao_status;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- fixed column names and placeholders; every value is bound.
		$sql     = 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE id = %d AND status = %s AND matbao_invoice_id = %s AND ' . $guard;
		$updated = $this->traced( $sql, array( Schema::invoice_table() ), fn(): mixed => $wpdb->query( $wpdb->prepare( $sql, $params ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( false === $updated ) {
			return RecordResult::FAILED;
		}
		if ( 0 === $updated ) {
			// Guard did not match, or the same values were written within the same second: both safe to skip.
			return RecordResult::STALE;
		}

		if ( null !== $alert && $changed ) {
			Monitor::log(
				'info',
				'invoice matbao status warning recorded',
				array(
					'invoice.id' => $read->id,
					'error_code' => $alert->value,
				)
			);
		}

		return RecordResult::WRITTEN;
	}

	/**
	 * Marks invoices as attempted now, without touching what was read, so a failed lookup moves
	 * them to the back of the sync queue.
	 *
	 * @param int[] $invoice_ids Invoice row IDs.
	 */
	public function touch_matbao_checked( array $invoice_ids ): void {
		global $wpdb;

		if ( array() === $invoice_ids ) {
			return;
		}

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %d per ID.
		$sql = 'UPDATE %i SET matbao_checked_at = %s WHERE id IN (' . implode( ',', array_fill( 0, count( $invoice_ids ), '%d' ) ) . ')';
		$this->traced(
			$sql,
			array( Schema::invoice_table() ),
			fn(): mixed => $wpdb->query( $wpdb->prepare( $sql, array_merge( array( Schema::invoice_table(), current_time( 'mysql', true ) ), $invoice_ids ) ) )
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
	}

	/**
	 * SQL of the status sync query: one `%d` per final Mat Bao status.
	 *
	 * @param int $final_count Number of final Mat Bao statuses.
	 */
	private static function status_sync_sql( int $final_count ): string {
		return "SELECT * FROM %i WHERE status = %s AND matbao_invoice_id IS NOT NULL AND matbao_invoice_id <> '' AND template_form <> '' AND template_series <> '' AND (matbao_status IS NULL OR matbao_status NOT IN (" . implode( ',', array_fill( 0, $final_count, '%d' ) ) . ')) AND COALESCE(issued_on, DATE(created_at)) >= %s ORDER BY matbao_checked_at, id LIMIT %d';
	}

	/**
	 * Runs a `$wpdb->update()` of one row by ID inside a database span.
	 *
	 * @param string               $table   Table name.
	 * @param array<string, mixed> $data    Columns to set.
	 * @param int                  $id      Row ID.
	 * @return int|false Rows updated, or false on error.
	 */
	private function update_by_id( string $table, array $data, int $id ): int|false {
		global $wpdb;

		$sets     = implode( ', ', array_map( static fn( string $column ): string => $column . ' = %s', array_keys( $data ) ) );
		$template = 'UPDATE ' . $table . ' SET ' . $sets . ' WHERE id = %d';

		return $this->query_span( static fn(): string => $template, fn(): mixed => $wpdb->update( $table, $data, array( 'id' => $id ) ) );
	}

	/**
	 * Runs a `$wpdb->insert()` inside a database span.
	 *
	 * @param string               $table Table name.
	 * @param array<string, mixed> $data  Columns to set.
	 */
	private function insert_row( string $table, array $data ): void {
		global $wpdb;

		$columns  = array_keys( $data );
		$template = 'INSERT INTO ' . $table . ' (' . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', array_fill( 0, count( $columns ), '%s' ) ) . ')';

		$this->query_span( static fn(): string => $template, fn(): mixed => $wpdb->insert( $table, $data ) );
	}

	/**
	 * Runs a prepared statement inside a database span described by its value-free template.
	 *
	 * @param string             $sql    Statement as given to `prepare()`.
	 * @param array<int, string> $tables Table names for the `%i` placeholders, in order.
	 * @param \Closure           $query  Runs the statement.
	 */
	private function traced( string $sql, array $tables, \Closure $query ): mixed {
		return $this->query_span( static fn(): string => self::describe( $sql, ...$tables ), $query );
	}

	/**
	 * Runs $query in a `db.sql.query` span; with monitoring off or no open transaction nothing is built.
	 *
	 * @param \Closure $description Builds the value-free description.
	 * @param callable $query       Runs the statement; called exactly once.
	 */
	private function query_span( \Closure $description, callable $query ): mixed {
		// Spans only exist inside an open transaction; without one nothing is built and no SDK is loaded.
		if ( ! Monitor::is_active() || ! Monitor::has_open_transaction() ) {
			return $query();
		}

		$text      = $description();
		$operation = strtoupper( (string) strtok( $text, ' ' ) );

		return Monitor::span(
			'db.sql.query',
			$text,
			$query,
			static fn(): array => array(
				'db.system'    => 'mysql',
				'db.operation' => $operation,
			)
		);
	}

	/**
	 * The statement without values: `%i` becomes the table name, quoted literals and `= NULL`
	 * become `%s`, and `IN (...)` lists collapse to one placeholder so the shape does not depend
	 * on the number of values.
	 *
	 * @param string $sql       Statement as given to `prepare()`.
	 * @param string ...$tables Table names for the `%i` placeholders, in order.
	 */
	private static function describe( string $sql, string ...$tables ): string {
		$sql = (string) preg_replace_callback(
			'/%i/',
			static function () use ( &$tables ): string {
				return (string) array_shift( $tables );
			},
			$sql
		);
		$sql = (string) preg_replace( "/'(?:[^'\\\\]|\\\\.|'')*'/", '%s', $sql );
		$sql = (string) preg_replace( '/=\s*NULL\b/i', '= %s', $sql );

		return (string) preg_replace( '/\bIN\s*\(\s*(%[ds])(?:\s*,\s*%[ds])*\s*\)/i', 'IN ($1)', $sql );
	}

	/**
	 * Values of the error codes only the status sync sets and clears.
	 *
	 * @return list<string>
	 */
	private static function matbao_warning_codes(): array {
		return array_values(
			array_map(
				static fn( InvoiceErrorCode $code ): string => $code->value,
				array_filter( InvoiceErrorCode::cases(), static fn( InvoiceErrorCode $code ): bool => $code->is_matbao_status_warning() )
			)
		);
	}

	/**
	 * Records the start of a create call and returns the attempt ID.
	 *
	 * @param int $invoice_id Invoice row ID.
	 */
	public function start_attempt( int $invoice_id ): int {
		global $wpdb;

		$this->insert_row(
			Schema::attempt_table(),
			array(
				'invoice_id' => $invoice_id,
				'started_at' => current_time( 'mysql', true ),
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Closes an attempt with its outcome.
	 *
	 * @param int         $attempt_id  Attempt ID.
	 * @param string      $outcome     `success`, `failed`, `not_sent` (never reached create-invoice), `lookup_failed`,
	 *                                 `lookup_mismatch`, `abandoned` (closed by the recovery sweep or a stale update lock),
	 *                                 `updated` or `update_failed` (draft overwrite, DraftUpdater).
	 * @param string|null $error_kind  MatbaoError kind on failure.
	 * @param int|null    $http_status HTTP status, when a response was received.
	 * @param int|null    $api_code    Mat Bao `errorCode`, when present.
	 * @param string      $message     Mat Bao message or fixed text; never secrets.
	 */
	public function finish_attempt( int $attempt_id, string $outcome, ?string $error_kind = null, ?int $http_status = null, ?int $api_code = null, string $message = '' ): void {
		$this->update_by_id(
			Schema::attempt_table(),
			array(
				'finished_at' => current_time( 'mysql', true ),
				'outcome'     => $outcome,
				'error_kind'  => $error_kind,
				'http_status' => $http_status,
				'api_code'    => $api_code,
				'message'     => $message,
			),
			$attempt_id
		);
	}

	/**
	 * Attempts of an invoice, oldest first.
	 *
	 * @param int $invoice_id Invoice row ID.
	 * @return list<array<string, mixed>>
	 */
	public function attempts( int $invoice_id ): array {
		global $wpdb;

		$sql  = 'SELECT * FROM %i WHERE invoice_id = %d ORDER BY id';
		$rows = $this->traced( $sql, array( Schema::attempt_table() ), fn(): mixed => $wpdb->get_results( $wpdb->prepare( $sql, Schema::attempt_table(), $invoice_id ), ARRAY_A ) );

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Logs a status change this call made; a write that lost or kept the status logs nothing.
	 * Uses only what the caller knows (never reads the row), and Monitor::log() never throws, so
	 * telemetry cannot add a query or break the write.
	 *
	 * @param bool   $made       Whether the write changed the row.
	 * @param int    $invoice_id Invoice row ID.
	 * @param string $from       Status before.
	 * @param string $to         Status after.
	 * @param string $error_code Recorded error code, or empty.
	 * @return bool $made.
	 */
	private function changed( bool $made, int $invoice_id, string $from, string $to, string $error_code = '' ): bool {
		if ( $made && $from !== $to ) {
			Monitor::log(
				'info',
				'invoice status changed',
				array(
					'invoice.id' => $invoice_id,
					'from'       => $from,
					'to'         => $to,
					'error_code' => $error_code,
				)
			);
		}

		return $made;
	}
}
