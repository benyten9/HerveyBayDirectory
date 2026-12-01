<?php
/**
 * Owned exports, erasure requests and bounded runtime cleanup.
 *
 * @package DirectoristAIPro
 */

namespace DirectoristAIPro\Storage;

/** Privacy starts with storage; later modules extend source/file cleanup. */
final class Lifecycle {
	/** Operation outcomes that are final and fully reconciled; anything else is unresolved. */
	private const FINAL_OPERATION_STATES = "'succeeded','failed','partial','cancelled'";
	/** Run states that wait indefinitely for a human or browser. */
	private const WAITING_RUN_STATES = "'waiting_input','waiting_approval','waiting_browser'";
	/** Meta key persisting the retention scan position between passes. */
	private const CLEANUP_CURSOR = 'lifecycle_cleanup_cursor';

	/**
	 * Dedicated connection.
	 *
	 * @var Database
	 */
	private Database $db;

	/**
	 * Bind a site-scoped connection.
	 *
	 * @param Database $db Runtime database.
	 */
	public function __construct( Database $db ) {
		$this->db = $db;
	}

	/**
	 * Page through owned records; callers still apply live source visibility.
	 *
	 * @param Owner  $owner Server-resolved owner.
	 * @param string $conversation_id Owned conversation.
	 * @param string $collection Approved collection name.
	 * @param int    $after Last exported internal row ID.
	 * @param int    $limit Bounded page size.
	 * @return array Export page without credentials or hidden reasoning.
	 * @throws StorageException Unsupported export request.
	 */
	public function export( Owner $owner, string $conversation_id, string $collection, int $after = 0, int $limit = 100 ): array {
		if ( $after < 0 || $limit < 1 || $limit > 100 ) {
			throw new StorageException( 'Invalid export bounds.' );
		}
		$conversation     = ( new ConversationStore( $this->db ) )->get( $owner, $conversation_id );
		$conversations_id = (int) $conversation['id'];
		$runs             = $this->db->table( 'runs' );
		$artifacts        = $this->db->table( 'artifacts' );
		if ( in_array( $collection, array( 'turns', 'messages', 'runs', 'artifacts' ), true ) ) {
			$table = $this->db->table( $collection );
			$sql   = "SELECT t.* FROM $table t WHERE t.conversation_id=%d AND t.id>%d ORDER BY t.id LIMIT %d";
		} elseif ( in_array( $collection, array( 'steps', 'events', 'operations', 'usage_reservations' ), true ) ) {
			$table = $this->db->table( $collection );
			$sql   = "SELECT t.* FROM $table t INNER JOIN $runs r ON r.id=t.run_id WHERE r.conversation_id=%d AND t.id>%d ORDER BY t.id LIMIT %d";
		} elseif ( 'approvals' === $collection ) {
			$table = $this->db->table( 'approvals' );
			$sql   = "SELECT t.* FROM $table t INNER JOIN $artifacts a ON a.public_id=t.artifact_id AND a.version=t.artifact_version WHERE a.conversation_id=%d AND t.id>%d ORDER BY t.id LIMIT %d";
		} else {
			throw new StorageException( 'Unsupported export collection.' );
		}
		$rows = $this->db->rows( $sql, array( $conversations_id, $after, $limit ) );
		// Export has no native source verifier. Never export retained grounded facts.
		foreach ( $rows as &$row ) {
			// A recovery archive retains the original private producer audit. Raw
			// exports cannot revalidate its sources, regardless of the current phase.
			if ( 'steps' === $collection && 'evidence_snapshot' === ( $row['kind'] ?? null ) ) {
				$row['data_json'] = '{"status":"withheld","reason":"evidence_archive_private"}';
			}
			if ( 'messages' === $collection && 'assistant' === $row['role'] ) {
				$content = json_decode( $row['content_json'] );
				if ( isset( $content->grounded ) || isset( $content->provenance ) ) {
					$row['content_json']     = wp_json_encode(
						(object) array(
							'text'   => 'This saved grounded answer is unavailable in raw export.',
							'status' => 'withheld',
						)
					);
					$row['source_refs_json'] = '[]';
				}
			}
			$checkpoint = null;
			if ( 'runs' === $collection ) {
				$checkpoint = json_decode( $row['checkpoint_json'] );
			} elseif ( isset( $row['run_id'] ) ) {
				$checkpoint = json_decode( (string) $this->db->scalar( "SELECT checkpoint_json FROM $runs WHERE id=%d AND conversation_id=%d", array( (int) $row['run_id'], $conversations_id ) ) );
			}
			$sourced = isset( $checkpoint->grounded_input ) || isset( $checkpoint->grounded_hash ) || isset( $checkpoint->visitor_delivery_recovery_archive ) || isset( $checkpoint->visitor_delivery_replacement );
			foreach ( $checkpoint->tool_results ?? array() as $result ) {
				$sourced = $sourced || in_array( $result->response->operation ?? '', array( 'listing.search', 'listing.compare', 'knowledge.search' ), true );
			}
			if ( $sourced ) {
				foreach ( array( 'checkpoint_json', 'context_json', 'data_json', 'payload_json', 'receipt_json' ) as $field ) {
					if ( isset( $row[ $field ] ) ) {
						$row[ $field ] = '{"status":"withheld","reason":"grounded_export_revalidation_unavailable"}';
					}
				}
			}
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Hide owned data immediately and cancel future work; cleanup may be pending.
	 *
	 * @param Owner  $owner Actual owner.
	 * @param string $conversation_id Conversation to erase.
	 * @return void
	 * @throws StorageException Missing or inaccessible conversation.
	 */
	public function request_erasure( Owner $owner, string $conversation_id ): void {
		$this->db->transaction(
			function ( Database $db ) use ( $owner, $conversation_id ): void {
				$c    = $db->table( 'conversations' );
				$rows = $db->rows( "SELECT id FROM $c WHERE public_id=%s AND owner_ref=%s FOR UPDATE", array( $conversation_id, $owner->reference() ) );
				if ( ! $rows ) {
					throw new StorageException( 'Conversation is unavailable.' );
				}
				$id = (int) $rows[0]['id'];
				$db->query( "UPDATE $c SET erasure_requested=1,state_version=state_version+1 WHERE id=%d", array( $id ) );
				$runs = $db->table( 'runs' );
				// A queued/waiting run cannot be claimed after erasure, so settle it
				// here. A running lease keeps its fence and observes cancellation.
				$db->query( "UPDATE $runs SET cancel_requested=1,state='cancelled',state_version=state_version+1,lease_owner=NULL,lease_until=NULL,updated_at=UTC_TIMESTAMP() WHERE conversation_id=%d AND state IN ('queued','waiting_input','waiting_approval','waiting_browser')", array( $id ) );
				$db->query( "UPDATE $runs SET cancel_requested=1 WHERE conversation_id=%d AND state='running'", array( $id ) );
				$db->query( "UPDATE $c c LEFT JOIN $runs r ON r.id=c.active_run_id SET c.active_run_id=NULL,c.state_version=c.state_version+1 WHERE c.id=%d AND (r.id IS NULL OR r.state<>'running')", array( $id ) );
				$approvals = $db->table( 'approvals' );
				$artifacts = $db->table( 'artifacts' );
				$db->query( "UPDATE $approvals p INNER JOIN $artifacts a ON a.public_id=p.artifact_id AND a.version=p.artifact_version SET p.state='revoked' WHERE a.conversation_id=%d AND p.state IN ('staged','pending','approved')", array( $id ) );
				$this->revoke_unstarted_reservations( $db, $id );
				$tasks = $db->table( 'visitor_tasks' );
				$db->query( "UPDATE $tasks SET state='discarded',state_version=state_version+1,prepared_json='{}',proposal_hash=NULL,quote_id=NULL,quote_expires_at=NULL,updated_at=UTC_TIMESTAMP() WHERE conversation_public_id=%s AND owner_ref=%s AND state IN ('draft','ready','needs_input','unavailable')", array( $conversation_id, $owner->reference() ) );
				// Native records remain authoritative; completed chat inputs are not an accounting receipt.
				$db->query( "UPDATE $tasks SET prepared_json='{}',proposal_hash=NULL,quote_id=NULL,quote_expires_at=NULL WHERE conversation_public_id=%s AND owner_ref=%s AND state NOT IN ('executing','unknown')", array( $conversation_id, $owner->reference() ) );
				$receipts   = $db->table( 'task_receipts' );
				$rows       = $db->rows( "SELECT t.task_id,r.state AS run_state,v.state AS task_state FROM $receipts t LEFT JOIN $runs r ON r.public_id=t.run_id AND r.owner_ref=t.owner_ref LEFT JOIN $tasks v ON v.public_id=t.task_id AND v.owner_ref=t.owner_ref WHERE t.owner_ref=%s AND t.state NOT IN ('completed','released') AND (r.conversation_id=%d OR v.conversation_public_id=%s)", array( $owner->reference(), $id, $conversation_id ) );
				$accounting = new \DirectoristAIPro\AI\TaskAccounting( $db );
				foreach ( $rows as $receipt ) {
					if ( 'discarded' === $receipt['task_state'] || 'cancelled' === $receipt['run_state'] ) {
						$accounting->finish( $owner, $receipt['task_id'], 'cancelled' );
					} else {
						$accounting->uncertain( $owner, $receipt['task_id'] );
					}
				}
			},
			true
		);
	}

	/**
	 * Neutralize reserved approvals whose effect has not begun.
	 *
	 * Lock order is approval then operation, matching EffectLedger::reserve, which
	 * refuses to create or start an operation for a revoked approval. A reserved
	 * approval whose operation is still pending is revoked and the operation is
	 * cancelled (its target locks released): start_operation only claims a pending
	 * row, so a worker that already reserved cannot begin native work afterwards.
	 * A running, unknown or already finished operation is never altered and its
	 * approval stays reserved, so ApprovalService::complete can still consume it;
	 * cleanup revokes it once the operation is resolved.
	 *
	 * @param Database $db Open transaction.
	 * @param int      $conversation_id Internal conversation ID.
	 * @return void
	 */
	private function revoke_unstarted_reservations( Database $db, int $conversation_id ): void {
		$approvals  = $db->table( 'approvals' );
		$artifacts  = $db->table( 'artifacts' );
		$operations = $db->table( 'operations' );
		$locks      = $db->table( 'target_locks' );
		$reserved   = $db->rows( "SELECT p.id FROM $approvals p INNER JOIN $artifacts a ON a.public_id=p.artifact_id AND a.version=p.artifact_version WHERE a.conversation_id=%d AND p.state='reserved' ORDER BY p.id", array( $conversation_id ) );
		foreach ( $reserved as $row ) {
			$approval = $db->rows( "SELECT id,state,reserved_operation_public_id FROM $approvals WHERE id=%d FOR UPDATE", array( (int) $row['id'] ) );
			if ( ! $approval || 'reserved' !== $approval[0]['state'] ) {
				continue;
			}
			$operation = null === $approval[0]['reserved_operation_public_id'] ? array() : $db->rows( "SELECT id,state FROM $operations WHERE public_id=%s FOR UPDATE", array( $approval[0]['reserved_operation_public_id'] ) );
			if ( $operation && 'pending' === $operation[0]['state'] ) {
				$db->query( "DELETE FROM $locks WHERE operation_id=%d", array( (int) $operation[0]['id'] ) );
				$db->query( "UPDATE $operations SET state='cancelled',receipt_json=IF(JSON_VALID(receipt_json),JSON_SET(receipt_json,'$.state','cancelled'),receipt_json),updated_at=UTC_TIMESTAMP() WHERE id=%d AND state='pending'", array( (int) $operation[0]['id'] ) );
			} elseif ( $operation && 'cancelled' !== $operation[0]['state'] ) {
				continue;
			}
			$db->query( "UPDATE $approvals SET state='revoked' WHERE id=%d AND state='reserved'", array( (int) $approval[0]['id'] ) );
		}
	}

	/**
	 * Purge a bounded batch, preserving and reporting active/unknown effects.
	 *
	 * @param int $limit Maximum conversations inspected in this batch.
	 * @param int $after Last scanned internal conversation ID.
	 * @return array Purged/held conversation IDs and reasons.
	 * @throws StorageException Invalid batch size.
	 */
	public function cleanup( int $limit = 100, int $after = 0 ): array {
		$this->db->readiness()->assert_ready();
		if ( $limit < 1 || $limit > 100 || $after < 0 ) {
			throw new StorageException( 'Invalid cleanup bounds.' );
		}
		$db         = $this->db;
		$c          = $db->table( 'conversations' );
		$candidates = $db->rows( "SELECT id,public_id FROM $c WHERE id>%d AND (erasure_requested=1 OR expires_at<=UTC_TIMESTAMP()) ORDER BY id LIMIT %d", array( $after, $limit ) );
		$report     = array(
			'purged'     => array(),
			'held'       => array(),
			'next_after' => $after,
			'has_more'   => count( $candidates ) === $limit,
		);
		$reconcile  = array();
		foreach ( $candidates as $candidate ) {
			$report['next_after'] = (int) $candidate['id'];
			$outcome              = $db->transaction(
				function ( Database $db ) use ( $c, $candidate, &$reconcile ): string {
					$reconcile = array();
					$id        = (int) $candidate['id'];
					$rows      = $db->rows( "SELECT * FROM $c WHERE id=%d AND (erasure_requested=1 OR expires_at<=UTC_TIMESTAMP()) FOR UPDATE", array( $id ) );
					if ( ! $rows ) {
						return 'changed';
					}
					$runs       = $db->table( 'runs' );
					$operations = $db->table( 'operations' );
					$active     = (int) $db->scalar( "SELECT COUNT(*) FROM $runs WHERE conversation_id=%d AND state NOT IN ('succeeded','failed','cancelled','partial')", array( $id ) );
					if ( $active || $this->unresolved_operations( $db, $id ) || null !== $rows[0]['active_run_id'] ) {
						return 'active_or_unresolved';
					}
					// A terminal run may still owe its receipt a transition. Persist it now,
					// before the run row it is derived from disappears.
					foreach ( $db->rows( "SELECT public_id FROM $runs WHERE conversation_id=%d ORDER BY id", array( $id ) ) as $run ) {
						$pending = \DirectoristAIPro\AI\TaskRuntime::settle( $db, $run['public_id'] );
						if ( null !== $pending ) {
							$reconcile[] = $pending;
						}
					}
					$artifacts = $db->table( 'artifacts' );
					$approvals = $db->table( 'approvals' );
					// Preserve minimal deduplication/audit metadata, remove personal payloads.
					$db->query( "UPDATE $operations o INNER JOIN $runs r ON r.id=o.run_id SET o.receipt_json='{}' WHERE r.conversation_id=%d", array( $id ) );
					$db->query( "UPDATE $approvals p INNER JOIN $artifacts a ON a.public_id=p.artifact_id AND a.version=p.artifact_version SET p.review_json='{}',p.state='revoked' WHERE a.conversation_id=%d", array( $id ) );
					foreach ( array( 'steps', 'events', 'usage_reservations' ) as $child ) {
						$table = $db->table( $child );
						$db->query( "DELETE t FROM $table t INNER JOIN $runs r ON r.id=t.run_id WHERE r.conversation_id=%d", array( $id ) );
					}
					foreach ( array( 'turns', 'messages', 'artifacts', 'runs' ) as $child ) {
						$table = $db->table( $child );
						$db->query( "DELETE FROM $table WHERE conversation_id=%d", array( $id ) );
					}
					$db->query( "DELETE FROM $c WHERE id=%d", array( $id ) );
					return 'purged';
				},
				true
			);
			if ( 'purged' === $outcome ) {
				$report['purged'][] = $candidate['public_id'];
				$this->schedule_reconciliation( $reconcile );
			} elseif ( 'changed' !== $outcome ) {
				$report['held'][ $candidate['public_id'] ] = $outcome;
			}
		}
		return $report;
	}

	/**
	 * Count effects of a conversation that are not yet final.
	 *
	 * An operation belongs to a conversation through the run that proposed it or,
	 * for effects that have no run (such as an import launch), through the
	 * approval reserved for it and that approval's artifact.
	 *
	 * @param Database $db Open transaction or connection.
	 * @param int      $conversation_id Internal conversation ID.
	 * @return int Unresolved operation count.
	 */
	private function unresolved_operations( Database $db, int $conversation_id ): int {
		$runs       = $db->table( 'runs' );
		$operations = $db->table( 'operations' );
		$approvals  = $db->table( 'approvals' );
		$artifacts  = $db->table( 'artifacts' );
		$final      = self::FINAL_OPERATION_STATES;
		return (int) $db->scalar( "SELECT (SELECT COUNT(*) FROM $operations o INNER JOIN $runs r ON r.id=o.run_id WHERE r.conversation_id=%d AND o.state NOT IN ($final)) + (SELECT COUNT(*) FROM $operations o INNER JOIN $approvals p ON p.reserved_operation_public_id=o.public_id INNER JOIN $artifacts a ON a.public_id=p.artifact_id AND a.version=p.artifact_version WHERE a.conversation_id=%d AND o.state NOT IN ($final))", array( $conversation_id, $conversation_id ) );
	}

	/**
	 * Schedule managed receipt reconciliation after the outcome has committed.
	 *
	 * @param array $targets Task and owner coordinates from TaskRuntime::settle.
	 * @return void
	 */
	private function schedule_reconciliation( array $targets ): void {
		foreach ( $targets as $target ) {
			try {
				( new \DirectoristAIPro\AI\ManagedReceiptReconciler( $this->db ) )->schedule( $target['task_id'], $target['owner_ref'] );
			} catch ( \Throwable $error ) {
				// The uncertain receipt is durable; the reconciler's recovery sweep finds it.
				unset( $error );
			}
		}
	}

	/**
	 * Scan consecutive cleanup windows from a persisted cursor.
	 *
	 * A conversation held for an active run or unresolved operation stays in the
	 * table, so a scan that always restarts at the lowest ID is pinned by the
	 * first window of held rows. The cursor moves past every inspected window and
	 * wraps to the start only after the last candidate, so held rows are revisited
	 * once per full cycle and can never starve later expired or erased ones.
	 *
	 * @param int $limit Conversations inspected per window.
	 * @param int $windows Maximum windows in this invocation.
	 * @return array Merged purged/held reports and the persisted cursor.
	 * @throws StorageException Invalid bounds.
	 */
	public function cleanup_pass( int $limit = 100, int $windows = 10 ): array {
		if ( $windows < 1 || $windows > 100 ) {
			throw new StorageException( 'Invalid cleanup bounds.' );
		}
		$meta   = $this->db->table( 'meta' );
		$cursor = (int) $this->db->scalar( "SELECT value FROM $meta WHERE name=%s", array( self::CLEANUP_CURSOR ) );
		$total  = array(
			'purged'     => array(),
			'held'       => array(),
			'next_after' => $cursor,
			'has_more'   => false,
		);
		for ( $window = 0; $window < $windows; ++$window ) {
			$report = $this->cleanup( $limit, $cursor );
			$cursor = $report['has_more'] ? $report['next_after'] : 0;
			$total  = array(
				'purged'     => array_merge( $total['purged'], $report['purged'] ),
				'held'       => $total['held'] + $report['held'],
				'next_after' => $cursor,
				'has_more'   => $report['has_more'],
			);
			$this->db->query( "INSERT INTO $meta (name,value) VALUES (%s,%s) ON DUPLICATE KEY UPDATE value=VALUES(value)", array( self::CLEANUP_CURSOR, (string) $cursor ) );
			if ( ! $report['has_more'] ) {
				break;
			}
		}
		return $total;
	}

	/**
	 * Cancel waiting runs that were abandoned, through the ordinary run state machine.
	 *
	 * A run waiting for a human or the browser keeps its conversation reachable
	 * (ConversationStore honors active_run_id past expiry) and makes retention
	 * hold it forever. Once the conversation itself is past retention and the run
	 * has been idle for the grace period, the wait is abandoned: the run becomes
	 * cancelled with a run.state event exactly like a user cancellation, the
	 * conversation's queued runs are cancelled with it and its active pointer is
	 * released, so ordinary retention can purge it. A conversation with an erasure
	 * request is settled without the grace period. Running runs, runs with an
	 * unresolved operation (by run, or by the conversation's approvals) and
	 * anything not waiting are never touched. Receipts are settled in the same
	 * transaction as the cancellation, which leaves an uncertain provider charge
	 * uncertain; its reconciliation is scheduled after commit.
	 *
	 * @param int $grace_days Idle days past conversation expiry before abandonment.
	 * @param int $limit Maximum runs cancelled per invocation.
	 * @return array Cancelled run public IDs.
	 * @throws StorageException Invalid bounds.
	 */
	public function expire_abandoned_runs( int $grace_days, int $limit = 100 ): array {
		$this->db->readiness()->assert_ready();
		if ( $grace_days < 1 || $grace_days > 365 || $limit < 1 || $limit > 500 ) {
			throw new StorageException( 'Invalid abandoned-run bounds.' );
		}
		$db            = $this->db;
		$runs          = $db->table( 'runs' );
		$conversations = $db->table( 'conversations' );
		$operations    = $db->table( 'operations' );
		$approvals     = $db->table( 'approvals' );
		$artifacts     = $db->table( 'artifacts' );
		$final         = self::FINAL_OPERATION_STATES;
		// Runs whose conversation still owns an unresolved effect are excluded before
		// the LIMIT, so they can never occupy the batch and starve later abandoned runs.
		$candidates = $db->rows(
			"SELECT r.id FROM $runs r INNER JOIN $conversations c ON c.id=r.conversation_id WHERE r.state IN (" . self::WAITING_RUN_STATES . ') AND (c.erasure_requested=1 OR (c.expires_at<=UTC_TIMESTAMP() AND r.updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL %d DAY)))'
			. " AND NOT EXISTS (SELECT 1 FROM $operations o INNER JOIN $runs r2 ON r2.id=o.run_id WHERE r2.conversation_id=c.id AND o.state NOT IN ($final))"
			. " AND NOT EXISTS (SELECT 1 FROM $operations o INNER JOIN $approvals p ON p.reserved_operation_public_id=o.public_id INNER JOIN $artifacts a ON a.public_id=p.artifact_id AND a.version=p.artifact_version WHERE a.conversation_id=c.id AND o.state NOT IN ($final))"
			. ' ORDER BY r.id LIMIT %d',
			array( $grace_days, $limit )
		);
		$cancelled  = array();
		$reconcile  = array();
		foreach ( $candidates as $candidate ) {
			$settled   = $db->transaction(
				function ( Database $db ) use ( $candidate, $grace_days ): array {
					return $this->cancel_abandoned( $db, (int) $candidate['id'], $grace_days );
				},
				true
			);
			$cancelled = array_merge( $cancelled, $settled['runs'] );
			$reconcile = array_merge( $reconcile, $settled['reconcile'] );
		}
		$this->schedule_reconciliation( $reconcile );
		return $cancelled;
	}

	/**
	 * Cancel one abandoned waiting run and its conversation's queued runs.
	 *
	 * Lock order is run then conversation, as in Dispatcher::cancel. A clarification
	 * reply locks the conversation first, so waiting for the conversation here
	 * could close a deadlock cycle: the conversation is taken without waiting and a
	 * busy one is simply skipped until the next sweep. Receipts are settled in the
	 * same transaction, so no committed cancellation can leave one unsettled.
	 *
	 * @param Database $db Open transaction.
	 * @param int      $run_id Internal waiting run ID.
	 * @param int      $grace_days Idle days past conversation expiry.
	 * @return array Cancelled public IDs and managed receipts to reconcile after commit.
	 */
	private function cancel_abandoned( Database $db, int $run_id, int $grace_days ): array {
		$none          = array(
			'runs'      => array(),
			'reconcile' => array(),
		);
		$runs          = $db->table( 'runs' );
		$conversations = $db->table( 'conversations' );
		$run           = $db->rows( "SELECT id,public_id,conversation_id FROM $runs WHERE id=%d AND state IN (" . self::WAITING_RUN_STATES . ') FOR UPDATE', array( $run_id ) );
		if ( ! $run ) {
			return $none;
		}
		$conversation = $this->lock_without_waiting( $db, "SELECT id,erasure_requested FROM $conversations WHERE id=%d AND (erasure_requested=1 OR expires_at<=UTC_TIMESTAMP())", array( (int) $run[0]['conversation_id'] ) );
		$idle         = (int) $db->scalar( "SELECT COUNT(*) FROM $runs WHERE id=%d AND updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL %d DAY)", array( $run_id, $grace_days ) );
		if ( ! $conversation || ( ! $idle && ! (int) $conversation[0]['erasure_requested'] ) || $this->unresolved_operations( $db, (int) $conversation[0]['id'] ) ) {
			return $none;
		}
		$targets   = $db->rows( "SELECT id,public_id FROM $runs WHERE conversation_id=%d AND (id=%d OR state='queued') ORDER BY id FOR UPDATE", array( (int) $conversation[0]['id'], $run_id ) );
		$store     = new \DirectoristAIPro\Runtime\RunStore( $db );
		$reconcile = array();
		foreach ( $targets as $target ) {
			$db->query( "UPDATE $runs SET cancel_requested=1,state='cancelled',state_version=state_version+1,lease_owner=NULL,lease_until=NULL,updated_at=UTC_TIMESTAMP() WHERE id=%d", array( (int) $target['id'] ) );
			$store->event_in_transaction(
				(int) $target['id'],
				'run.state',
				(object) array(
					'state'  => 'cancelled',
					'reason' => 'abandoned',
				)
			);
			$pending = \DirectoristAIPro\AI\TaskRuntime::settle( $db, $target['public_id'] );
			if ( null !== $pending ) {
				$reconcile[] = $pending;
			}
		}
		$db->query( "UPDATE $conversations SET active_run_id=NULL,state_version=state_version+1 WHERE id=%d AND active_run_id IN (" . implode( ',', array_map( static fn( array $target ): int => (int) $target['id'], $targets ) ) . ')', array( (int) $conversation[0]['id'] ) );
		return array(
			'runs'      => array_column( $targets, 'public_id' ),
			'reconcile' => $reconcile,
		);
	}

	/**
	 * Read-and-lock rows for update, or report none when another transaction holds them.
	 *
	 * Uses SKIP LOCKED where the server has it (MySQL 8.0.1+, MariaDB 10.6+).
	 * Otherwise the lock wait is capped at one second for this dedicated session
	 * and a timeout counts as busy. Either way a busy row is skipped, never awaited.
	 *
	 * @param Database $db Open transaction.
	 * @param string   $select SELECT without a locking clause.
	 * @param array    $parameters Bound values.
	 * @return array Locked rows, empty when absent or busy.
	 * @throws StorageException Any failure other than a busy row.
	 */
	private function lock_without_waiting( Database $db, string $select, array $parameters ): array {
		try {
			return $db->rows( $select . ' FOR UPDATE SKIP LOCKED', $parameters );
		} catch ( StorageException $error ) {
			if ( 1064 !== (int) $error->getCode() && 1064 !== (int) ( $error->getPrevious() ? $error->getPrevious()->getCode() : 0 ) ) {
				throw $error;
			}
		}
		$timeout = (int) $db->scalar( 'SELECT @@SESSION.innodb_lock_wait_timeout' );
		$db->query( 'SET SESSION innodb_lock_wait_timeout=1' );
		try {
			return $db->rows( $select . ' FOR UPDATE', $parameters );
		} catch ( StorageException $error ) {
			if ( ! Database::is_lock_abort( $error ) || Database::ERROR_DEADLOCK === (int) $error->getCode() ) {
				throw $error;
			}
			return array();
		} finally {
			$db->query( 'SET SESSION innodb_lock_wait_timeout=' . max( 1, $timeout ) );
		}
	}

	/**
	 * Expire bounded terminal-run progress records and old minimal audit data.
	 *
	 * @param int $audit_days Site audit-retention policy.
	 * @param int $limit Maximum records per collection per invocation.
	 * @return array Removed row counts by collection.
	 * @throws StorageException Invalid retention bounds.
	 */
	public function prune_records( int $audit_days = 90, int $limit = 100 ): array {
		$this->db->readiness()->assert_ready();
		if ( $audit_days < 1 || $audit_days > 365 || $limit < 1 || $limit > 1000 ) {
			throw new StorageException( 'Invalid retention bounds.' );
		}
		$db         = $this->db;
		$runs       = $db->table( 'runs' );
		$events     = $db->table( 'events' );
		$operations = $db->table( 'operations' );
		$approvals  = $db->table( 'approvals' );
		$usage      = $db->table( 'usage_reservations' );
		$windows    = $db->table( 'usage_windows' );
		$report     = array(
			'events'             => 0,
			'operations'         => 0,
			'approvals'          => 0,
			'usage_reservations' => 0,
			'usage_windows'      => 0,
		);
		// Terminal events can expire independently of the longer chat lifetime.
		$rows = $db->rows( "SELECT e.id FROM $events e LEFT JOIN $runs r ON r.id=e.run_id WHERE e.expires_at<=UTC_TIMESTAMP() AND (r.id IS NULL OR r.state IN ('succeeded','failed','partial','cancelled')) AND NOT EXISTS (SELECT 1 FROM $operations o WHERE o.run_id=e.run_id AND o.state NOT IN (" . self::FINAL_OPERATION_STATES . ')) ORDER BY e.id LIMIT %d', array( $limit ) );
		foreach ( $rows as $row ) {
			$db->query( "DELETE FROM $events WHERE id=%d AND expires_at<=UTC_TIMESTAMP()", array( (int) $row['id'] ) );
			$report['events'] += $db->affected();
		}
		$rows = $db->rows( "SELECT o.id FROM $operations o LEFT JOIN $runs r ON r.id=o.run_id WHERE o.state IN (" . self::FINAL_OPERATION_STATES . ") AND o.updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL %d DAY) AND (r.id IS NULL OR r.state IN ('succeeded','failed','partial','cancelled')) ORDER BY o.id LIMIT %d", array( $audit_days, $limit ) );
		foreach ( $rows as $row ) {
			$locks = $db->table( 'target_locks' );
			$db->query( "DELETE FROM $locks WHERE operation_id=%d", array( (int) $row['id'] ) );
			$db->query( "DELETE FROM $operations WHERE id=%d AND state IN (" . self::FINAL_OPERATION_STATES . ') AND updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL %d DAY)', array( (int) $row['id'], $audit_days ) );
			$report['operations'] += $db->affected();
		}
		// Reservations are written by public operation ID only (reserved_operation_id stays NULL).
		// Keep an old approval while its operation is unresolved: a running or unknown
		// effect still needs it to consume or reconcile.
		$rows = $db->rows( "SELECT p.id FROM $approvals p WHERE p.expires_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL %d DAY) AND NOT EXISTS (SELECT 1 FROM $operations o WHERE o.public_id=p.reserved_operation_public_id AND o.state NOT IN (" . self::FINAL_OPERATION_STATES . ')) ORDER BY p.id LIMIT %d', array( $audit_days, $limit ) );
		foreach ( $rows as $row ) {
			// Approval then operation, matching EffectLedger::reserve. The candidate is
			// locked and its bound operation re-read with a current (locking) read, so an
			// effect that began after the scan keeps its approval.
			$db->transaction(
				function ( Database $db ) use ( $row, $approvals, $operations, $audit_days, &$report ): void {
					$locked = $db->rows( "SELECT id,reserved_operation_public_id FROM $approvals WHERE id=%d AND expires_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL %d DAY) FOR UPDATE", array( (int) $row['id'], $audit_days ) );
					if ( ! $locked ) {
						return;
					}
					if ( null !== $locked[0]['reserved_operation_public_id'] && $db->rows( "SELECT id FROM $operations WHERE public_id=%s AND state NOT IN (" . self::FINAL_OPERATION_STATES . ') FOR UPDATE', array( $locked[0]['reserved_operation_public_id'] ) ) ) {
						return;
					}
					$db->query( "DELETE FROM $approvals WHERE id=%d", array( (int) $row['id'] ) );
					$report['approvals'] += $db->affected();
				},
				true
			);
		}
		$rows = $db->rows( "SELECT u.id FROM $usage u INNER JOIN $runs r ON r.id=u.run_id WHERE u.settled_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL %d DAY) AND r.state IN ('succeeded','failed','cancelled','partial') ORDER BY u.id LIMIT %d", array( $audit_days, $limit ) );
		foreach ( $rows as $row ) {
			$db->query( "DELETE FROM $usage WHERE id=%d AND settled_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL %d DAY)", array( (int) $row['id'], $audit_days ) );
			$report['usage_reservations'] += $db->affected();
		}
		$db->query( "DELETE FROM $windows WHERE window_start<DATE_SUB(UTC_TIMESTAMP(),INTERVAL %d DAY) LIMIT %d", array( $audit_days, $limit ) );
		$report['usage_windows'] += $db->affected();
		return $report;
	}
}
