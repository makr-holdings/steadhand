<?php
/**
 * Stores change-log entries in the {prefix}steadhand_log table, and reads them back for the owning agent.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Log;

use Steadhand\Abilities\PostReader;
use Steadhand\Pipeline\OptionRules;
use Steadhand\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * The change log. Every stored value is redacted and size-capped here, so no caller can store a secret or an
 * unbounded input by passing it in.
 */
final class DbLogger implements Logger {

	/** Largest stored input, in bytes of JSON. Larger input is replaced by a summary. */
	public const MAX_INPUT_BYTES = 16384;

	/**
	 * The most bytes of stored input for a refused call (a blocked entry). A larger input is stored as its summary, the same form an
	 * oversized input gets. A refused call changed nothing, and any agent that connects can make one, so it is held to this smaller size.
	 */
	private const MAX_BLOCKED_INPUT_BYTES = 2048;

	/**
	 * Largest input that is scanned for secrets, in bytes of JSON. Larger input is not scanned at all: it is replaced
	 * by the summary, so the scan never runs over a huge document.
	 */
	public const MAX_RAW_INPUT_BYTES = 262144;

	/** Largest stored message or guardrail note, in bytes. */
	public const MAX_MESSAGE_BYTES = 2000;

	/** Largest stored agent label, in bytes. */
	public const MAX_LABEL_BYTES = 191;

	/** Refused calls per user per minute that are stored. One marker row follows, then nothing more is stored. */
	public const REFUSALS_PER_MINUTE = 60;

	/**
	 * Refused calls per user in a rolling 24 hours that are stored, per-minute marker rows included. The daily marker row comes after
	 * them, so it is one row beyond this count. From this count on, a refused call is not
	 * stored at all: it is counted in the day's marker row (see count_dropped_refusal()). Only the daily cap counts; a call dropped by
	 * the per-minute limit is not counted.
	 */
	public const REFUSALS_PER_DAY = 1000;

	/** Newest daily-marker candidates read when a refused call is counted past the daily cap. See count_dropped_refusal(). */
	private const MARKER_CANDIDATES = 5;

	/** Days an entry is kept, unless the steadhand_log_retention_days filter says otherwise. */
	public const RETENTION_DAYS = 30;

	/** Most rows one delete statement removes while pruning. */
	public const PRUNE_BATCH = 1000;

	/** Most delete batches one prune pass runs. If the budget runs out, the next write continues the pruning. */
	public const PRUNE_MAX_BATCHES = 20;

	/** Longest retention a filter may ask for, in days. */
	private const MAX_RETENTION_DAYS = 3650;

	/** Most top-level key names kept in the summary of an oversized input. */
	private const MAX_KEYS = 50;

	/** Longest key name kept in the summary, in bytes. */
	private const MAX_KEY_BYTES = 100;

	/** Deepest nesting of stored input whose keys are redacted. Deeper arrays are replaced by a marker. */
	private const MAX_KEY_DEPTH = 20;

	/** Option that records when pruning last ran. Not autoloaded. */
	private const PRUNE_OPTION = 'steadhand_log_last_prune';

	/** Longest a stored object_type may be, in bytes. */
	private const MAX_OBJECT_TYPE_BYTES = 40;

	/** Ability names: steadhand/ and a lowercase slug. */
	private const ABILITY_PATTERN = '/^steadhand\/[a-z0-9-]{1,80}\z/';

	/** Every result a stored entry may have. */
	private const RESULTS = array(
		Entry::RESULT_OK,
		Entry::RESULT_BLOCKED,
		Entry::RESULT_FIXED,
		Entry::RESULT_ERROR,
	);

	/**
	 * Rows one delete statement removes while pruning.
	 *
	 * @var int
	 */
	private int $prune_batch;

	/**
	 * Delete statements one prune pass may run.
	 *
	 * @var int
	 */
	private int $prune_max_batches;

	/**
	 * Refused calls per user per rolling day that are stored before the daily cap applies.
	 *
	 * @var int
	 */
	private int $refusals_per_day;

	/**
	 * Constructor. The defaults are the production values; tests pass small numbers to reach the budget and the daily cap.
	 *
	 * @param int $prune_batch       Rows one delete statement removes, at least 1.
	 * @param int $prune_max_batches Delete statements one prune pass may run, at least 1.
	 * @param int $refusals_per_day  Refused calls per user per rolling day that are stored, at least 1.
	 */
	public function __construct( int $prune_batch = self::PRUNE_BATCH, int $prune_max_batches = self::PRUNE_MAX_BATCHES, int $refusals_per_day = self::REFUSALS_PER_DAY ) {
		$this->prune_batch       = max( 1, $prune_batch );
		$this->prune_max_batches = max( 1, $prune_max_batches );
		$this->refusals_per_day  = max( 1, $refusals_per_day );
	}

	/**
	 * Stores one entry.
	 *
	 * Returns true when the entry was stored, or when the throttle deliberately dropped it. Returns false when the
	 * entry is invalid or could not be written. Never throws.
	 *
	 * @param Entry $entry Entry to store.
	 * @return bool
	 */
	public function log( Entry $entry ): bool {
		try {
			return $this->write( $entry );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Applies the rules for one entry and stores it.
	 *
	 * @param Entry $entry Entry to store.
	 * @return bool
	 */
	private function write( Entry $entry ): bool {
		if ( ! in_array( $entry->result, self::RESULTS, true ) || 1 !== preg_match( self::ABILITY_PATTERN, $entry->ability ) ) {
			return false;
		}

		// Only refusals are throttled. An error is written after execute() ran, so it is always stored.
		if ( Entry::RESULT_BLOCKED === $entry->result ) {
			$counts = $this->refusal_counts( $entry->user_id );

			// A count that cannot be read (null) throttles nothing: the entry is stored below, so no refusal is lost.
			if ( null !== $counts ) {
				// At the daily cap the refusal is not stored at all. It is counted in the day's marker row, and true means it was counted.
				if ( $counts['day'] >= $this->refusals_per_day ) {
					return $this->count_dropped_refusal( $entry );
				}

				// Past the per-minute limit, nothing more is stored. True means the entry was handled, not that a row was written.
				if ( $counts['minute'] > self::REFUSALS_PER_MINUTE ) {
					return true;
				}

				// At the per-minute limit, one marker row says that later refusals are not being logged.
				if ( self::REFUSALS_PER_MINUTE === $counts['minute'] ) {
					$marker = new Entry(
						$entry->user_id,
						$entry->agent_label,
						$entry->ability,
						Entry::RESULT_BLOCKED,
						/* translators: Message stored in the change log when refused calls are being dropped. */
						__( 'Further refused calls from this user are not being logged for up to a minute.', 'steadhand' )
					);

					return $this->store( $marker, '{}' );
				}
			}
		}

		// Built after the throttle, so a refusal that is not stored does not pay for redacting its input.
		$summarised = false;
		$input_json = $this->input_json( $entry->input, $summarised );

		// A refused call's stored input is capped at MAX_BLOCKED_INPUT_BYTES. A refused input that input_json() summarised (too
		// large to scan, or too large after redaction) is always rebuilt here, so the option name and the key list are kept within the
		// cap whatever the input's size. A refused input that is short enough is stored as it is.
		if ( Entry::RESULT_BLOCKED === $entry->result && ( $summarised || strlen( $input_json ) > self::MAX_BLOCKED_INPUT_BYTES ) ) {
			$raw        = wp_json_encode( $entry->input );
			$input_json = $this->blocked_summary( $entry->ability, $entry->input, false === $raw ? 0 : strlen( $raw ) );
		}

		return $this->store( $entry, $input_json );
	}

	/**
	 * Builds the stored row and inserts it. Runs the listeners and retention after a successful insert.
	 *
	 * @param Entry  $entry      Entry to store.
	 * @param string $input_json Stored input, already redacted and capped.
	 * @return bool
	 */
	private function store( Entry $entry, string $input_json ): bool {
		$row = $this->row( $entry, $input_json, $entry->result, $entry->message );
		$id  = $this->insert( $row );
		if ( $id <= 0 ) {
			return false;
		}

		$this->announce( $id, array( 'id' => $id ) + $row );
		$this->prune_if_due();

		return true;
	}

	/**
	 * Builds the column values of one row. Every text value is redacted and capped here, so begin(), complete() and
	 * log() store the same things in the same way.
	 *
	 * @param Entry  $entry      The entry the row describes.
	 * @param string $input_json Stored input, already redacted and capped.
	 * @param string $result     The result to store.
	 * @param string $message    The message to store, before redaction.
	 * @return array<string, mixed>
	 */
	private function row( Entry $entry, string $input_json, string $result, string $message ): array {
		return array(
			'created_at'        => gmdate( 'Y-m-d H:i:s' ),
			'user_id'           => max( 0, $entry->user_id ),
			'agent_label'       => PostReader::cut_utf8( Redactor::text( $entry->agent_label ), self::MAX_LABEL_BYTES ),
			'ability'           => $entry->ability,
			'object_type'       => PostReader::cut_utf8( sanitize_key( $entry->object_type ), self::MAX_OBJECT_TYPE_BYTES ),
			'object_id'         => max( 0, $entry->object_id ),
			'input'             => $input_json,
			'result'            => $result,
			'message'           => PostReader::cut_utf8( Redactor::text( $message ), self::MAX_MESSAGE_BYTES ),
			'guardrail_notes'   => PostReader::cut_utf8( Redactor::text( $entry->guardrail_notes ), self::MAX_MESSAGE_BYTES ),
			'snapshot_id'       => max( 0, $entry->snapshot_id ),
			'undoable'          => $entry->undoable ? 1 : 0,
			'undone_by'         => 0,
			'after_snapshot_id' => max( 0, $entry->after_snapshot_id ),
		);
	}

	/**
	 * Inserts one row.
	 *
	 * @param array<string, mixed> $row Column values from row().
	 * @return int The new row ID, or 0 if the insert failed.
	 */
	private function insert( array $row ): int {
		global $wpdb;

		$inserted = $this->quietly(
			static fn(): mixed => $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Inserts into the change-log table; $wpdb->insert() escapes every value.
				Schema::table(),
				$row,
				array( '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d' )
			)
		);

		$id = (int) $wpdb->insert_id;

		return 1 === $inserted && $id > 0 ? $id : 0;
	}

	/**
	 * Reserves a row for a write that is about to run (see Logger::begin()).
	 *
	 * The row says the call started. Its result is error whatever the entry says, and it is never throttled.
	 *
	 * @param Entry $entry The call.
	 * @return int The row ID, or 0 if it could not be stored.
	 */
	public function begin( Entry $entry ): int {
		try {
			if ( 1 !== preg_match( self::ABILITY_PATTERN, $entry->ability ) ) {
				return 0;
			}

			$row = $this->row(
				$entry,
				$this->input_json( $entry->input ),
				Entry::RESULT_ERROR,
				/* translators: Message stored in the change log for a call whose outcome has not been recorded yet. */
				__( 'The call started, but no outcome was recorded.', 'steadhand' )
			);

			$id = $this->insert( $row );
			if ( $id > 0 ) {
				$this->prune_if_due();
			}

			return $id;
		} catch ( \Throwable ) {
			return 0;
		}
	}

	/**
	 * Records the outcome of a reserved write (see Logger::complete()).
	 *
	 * The outcome must be ok, fixed or error. The row is updated only when its ID and user ID both match. An update that
	 * changes nothing still succeeds when the row already holds exactly these values. The change-log listeners run once,
	 * here, when the row changed. Never throws.
	 *
	 * @param int   $id    The row ID that begin() returned.
	 * @param Entry $entry The outcome.
	 * @return bool
	 */
	public function complete( int $id, Entry $entry ): bool {
		try {
			return $this->update_row( $id, $entry );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Applies an outcome to a reserved row.
	 *
	 * @param int   $id    Row ID.
	 * @param Entry $entry Outcome.
	 * @return bool
	 */
	private function update_row( int $id, Entry $entry ): bool {
		global $wpdb;

		$results = array( Entry::RESULT_OK, Entry::RESULT_FIXED, Entry::RESULT_ERROR );
		if ( $id <= 0 || ! in_array( $entry->result, $results, true ) || 1 !== preg_match( self::ABILITY_PATTERN, $entry->ability ) ) {
			return false;
		}

		$user_id = max( 0, $entry->user_id );

		// The same values row() would store, so a completed row reads the same as one written by log().
		$values = array(
			'result'            => $entry->result,
			'message'           => PostReader::cut_utf8( Redactor::text( $entry->message ), self::MAX_MESSAGE_BYTES ),
			'object_type'       => PostReader::cut_utf8( sanitize_key( $entry->object_type ), self::MAX_OBJECT_TYPE_BYTES ),
			'object_id'         => max( 0, $entry->object_id ),
			'guardrail_notes'   => PostReader::cut_utf8( Redactor::text( $entry->guardrail_notes ), self::MAX_MESSAGE_BYTES ),
			'snapshot_id'       => max( 0, $entry->snapshot_id ),
			'undoable'          => $entry->undoable ? 1 : 0,
			'after_snapshot_id' => max( 0, $entry->after_snapshot_id ),
		);

		$table   = Schema::table();
		$updated = $this->quietly(
			static fn(): mixed => $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Updates one row of the change-log table; $wpdb->update() escapes every value.
				$table,
				$values,
				array(
					'id'      => $id,
					'user_id' => $user_id,
				),
				array( '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%d' ),
				array( '%d', '%d' )
			)
		);

		if ( false === $updated ) {
			return false;
		}

		// Read the row back. Zero rows changed is fine when the row already holds these values; it is a failure when the
		// row is missing or holds something else.
		$sql    = "SELECT /* steadhand:log_row */ * FROM {$table} WHERE id = %d AND user_id = %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is fixed; every value is bound by prepare().
		$stored = $this->one_row( CheckedRead::rows( $wpdb->prepare( $sql, $id, $user_id ) ), $id, $user_id ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- See the comment above.

		// A read that fails, or a row that is missing or is not this one, is a failed write.
		if ( null === $stored ) {
			return false;
		}

		foreach ( $values as $column => $value ) {
			if ( (string) ( $stored[ $column ] ?? '' ) !== (string) $value ) {
				return false;
			}
		}

		if ( 1 === (int) $updated ) {
			$this->announce( $id, $this->typed( $id, $stored ) );
		}

		return true;
	}

	/**
	 * Reads one change-log row, but only when it belongs to the given user. Returns null for a row of another user, for a
	 * missing row, when the table is not ready, and when the read did not run cleanly or returns a row other than the one
	 * asked for (a stale row from an earlier query is never returned). The row has the same PHP types typed() gives a new
	 * entry. Never throws.
	 *
	 * @param int $id      Row ID.
	 * @param int $user_id The agent whose row it must be.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id, int $user_id ): ?array {
		global $wpdb;

		try {
			if ( $id <= 0 || $user_id <= 0 || ! Schema::ready() ) {
				return null;
			}

			$table = Schema::table();
			$sql   = "SELECT /* steadhand:log_row */ * FROM {$table} WHERE id = %d AND user_id = %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is fixed; every value is bound by prepare().
			$row   = $this->one_row( CheckedRead::rows( $wpdb->prepare( $sql, $id, $user_id ) ), $id, $user_id ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- See the comment above.

			return null !== $row ? $this->typed( $id, $row ) : null;
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * Marks a change as undone by the given change-log row: sets undone_by, when the row is the given user's, is not yet
	 * undone and is undoable. One conditional statement, so two undo calls for the same row cannot both succeed.
	 *
	 * @param int $id         Row ID of the change that was undone.
	 * @param int $user_id    The agent whose row it must be.
	 * @param int $undone_by  The change-log row ID of the undo call. Must be above 0.
	 * @return bool True only when exactly one row changed.
	 */
	public function mark_undone( int $id, int $user_id, int $undone_by ): bool {
		global $wpdb;

		try {
			if ( $id <= 0 || $user_id <= 0 || $undone_by <= 0 || ! Schema::ready() ) {
				return false;
			}

			$table   = Schema::table();
			$changed = $this->quietly(
				static function () use ( $wpdb, $table, $id, $user_id, $undone_by ): mixed {
					// The table name is fixed (see Schema::table()); every value is bound by prepare().
					return $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One conditional update of one change-log row.
						$wpdb->prepare( "UPDATE {$table} SET undone_by = %d WHERE id = %d AND user_id = %d AND undone_by = 0 AND undoable = 1", $undone_by, $id, $user_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- See the comment above.
					);
				}
			);

			return 1 === (int) $changed;
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Counts the calls this user made to the listed abilities in the last N seconds, that were stored as ok, fixed or
	 * error. Refusals are not counted.
	 *
	 * Fails closed: a malformed ability name or a failed query returns PHP_INT_MAX, so a caller that compares the count
	 * with a limit refuses. An empty list returns 0.
	 *
	 * @param int      $user_id   Agent user ID.
	 * @param string[] $abilities Ability names, each in the form steadhand/<name>.
	 * @param int      $seconds   Length of the window, in seconds.
	 * @return int
	 */
	public function count_recent( int $user_id, array $abilities, int $seconds ): int {
		try {
			return $this->count_since( $user_id, $abilities, $seconds );
		} catch ( \Throwable ) {
			return PHP_INT_MAX;
		}
	}

	/**
	 * Runs the count for count_recent().
	 *
	 * @param int      $user_id   Agent user ID.
	 * @param string[] $abilities Ability names.
	 * @param int      $seconds   Window, in seconds.
	 * @return int
	 */
	private function count_since( int $user_id, array $abilities, int $seconds ): int {
		global $wpdb;

		if ( array() === $abilities ) {
			return 0;
		}

		$names = array();
		foreach ( $abilities as $ability ) {
			if ( ! is_string( $ability ) || 1 !== preg_match( self::ABILITY_PATTERN, $ability ) ) {
				return PHP_INT_MAX;
			}
			$names[] = $ability;
		}

		$counted = array( Entry::RESULT_OK, Entry::RESULT_FIXED, Entry::RESULT_ERROR );
		// The placeholders are built from counts only. Every value is bound by prepare().
		$result_marks  = implode( ', ', array_fill( 0, count( $counted ), '%s' ) );
		$ability_marks = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
		$table         = Schema::table();
		$since         = gmdate( 'Y-m-d H:i:s', time() - max( 0, $seconds ) );
		$sql           = "SELECT /* steadhand:log_count */ COUNT(*) AS total FROM {$table} WHERE user_id = %d AND result IN ({$result_marks}) AND ability IN ({$ability_marks}) AND created_at >= %s"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is fixed and the placeholders come from counts; every value is bound by prepare().
		$args          = array_merge( array( max( 0, $user_id ) ), $counted, $names, array( $since ) );

		// A read that fails, or a count that is not one whole number, is PHP_INT_MAX, so the limit refuses.
		return self::single_total(
			CheckedRead::rows(
				$wpdb->prepare( $sql, ...$args ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement is built from fixed fragments; every value is bound by prepare().
			)
		) ?? PHP_INT_MAX;
	}

	/**
	 * The count in a checked read of one `COUNT(*) AS total` statement. Null unless the read has exactly one row and its total
	 * is a string or int of digits only. A count that is not clean is never taken as a number.
	 *
	 * @param array<int, array<string, mixed>>|null $rows The rows from CheckedRead::rows(), or null when the read failed.
	 * @return int|null
	 */
	private static function single_total( ?array $rows ): ?int {
		return self::count_column( $rows, 'total' );
	}

	/**
	 * The count in one column of a checked read of one aggregate statement. Null unless the read has exactly one row and the column is a
	 * string or int of digits only.
	 *
	 * @param array<int, array<string, mixed>>|null $rows   The rows from CheckedRead::rows(), or null when the read failed.
	 * @param string                                $column The column that holds the count.
	 * @return int|null
	 */
	private static function count_column( ?array $rows, string $column ): ?int {
		if ( null === $rows || 1 !== count( $rows ) || ! array_key_exists( $column, $rows[0] ) ) {
			return null;
		}

		$total = $rows[0][ $column ];
		if ( is_int( $total ) ) {
			$total = (string) $total;
		}
		if ( ! is_string( $total ) || 1 !== preg_match( '/^[0-9]+\z/', $total ) ) {
			return null;
		}

		return (int) $total;
	}

	/**
	 * The one row of a checked read that is the row asked for. Null when the read failed, when it has no row or more than
	 * one, when its ID is not the asked ID, or when its user is not the asked user (checked only when $user_id is given).
	 *
	 * @param array<int, array<string, mixed>>|null $rows    The rows from CheckedRead::rows(), or null when the read failed.
	 * @param int                                   $id      The row ID asked for.
	 * @param int|null                              $user_id The user the row must belong to, or null to check no user.
	 * @return array<string, mixed>|null
	 */
	private function one_row( ?array $rows, int $id, ?int $user_id ): ?array {
		if ( null === $rows || 1 !== count( $rows ) ) {
			return null;
		}

		$row = $rows[0];
		if ( (string) ( $row['id'] ?? '' ) !== (string) $id ) {
			return null;
		}
		if ( null !== $user_id && (string) ( $row['user_id'] ?? '' ) !== (string) $user_id ) {
			return null;
		}

		return $row;
	}

	/**
	 * Tells listeners that an entry was stored. A listener that throws cannot change the outcome.
	 *
	 * @param int                  $id  Stored row ID.
	 * @param array<string, mixed> $row The stored row, redacted.
	 */
	private function announce( int $id, array $row ): void {
		try {
			do_action( 'steadhand_log_entry_stored', $id, $row );
		} catch ( \Throwable ) {
			// Deliberately ignored: the entry is stored, and a listener cannot change that.
			return;
		}
	}

	/**
	 * The stored row with the same PHP types that row() gives a new entry, so a listener sees one shape from log() and
	 * from complete(). The database returns every column as a string.
	 *
	 * @param int                  $id     Row ID.
	 * @param array<string, mixed> $stored The row as read back from the database.
	 * @return array<string, mixed>
	 */
	private function typed( int $id, array $stored ): array {
		$row = array( 'id' => $id ) + $stored;
		foreach ( array( 'user_id', 'object_id', 'snapshot_id', 'after_snapshot_id', 'undoable', 'undone_by' ) as $column ) {
			if ( isset( $row[ $column ] ) ) {
				$row[ $column ] = (int) $row[ $column ];
			}
		}

		return $row;
	}

	/**
	 * Redacts and caps the input for storage.
	 *
	 * Never stores an unredacted document, and never a document cut in the middle. Input over MAX_RAW_INPUT_BYTES, input
	 * that cannot be encoded, and input that is still too large after redaction are not stored as they are. They are
	 * replaced by a summary: whether it was truncated, its original size and its top-level key names, each key redacted.
	 * The input over MAX_RAW_INPUT_BYTES is not scanned at all.
	 *
	 * @param array<string, mixed> $input      Input as given.
	 * @param bool                 $summarised Set to true when the result is a summary rather than the redacted input.
	 * @return string JSON text.
	 */
	private function input_json( array $input, bool &$summarised = false ): string {
		$raw = wp_json_encode( $input );
		if ( false === $raw || strlen( $raw ) > self::MAX_RAW_INPUT_BYTES ) {
			$summarised = true;

			return $this->summary( $input, false === $raw ? 0 : strlen( $raw ) );
		}

		$value    = Redactor::value( $input );
		$redacted = is_array( $value ) ? $this->redact_keys( $value ) : array();
		if ( array() === $redacted ) {
			return '{}';
		}

		$json = wp_json_encode( $redacted );
		if ( false !== $json && strlen( $json ) <= self::MAX_INPUT_BYTES ) {
			return $json;
		}

		$summarised = true;

		return $this->summary( $input, strlen( $raw ) );
	}

	/**
	 * Builds the summary stored in place of an input that is too large, cannot be encoded, or is not scanned.
	 *
	 * @param array<array-key, mixed> $input Input as given.
	 * @param int                     $bytes Original size in bytes of JSON, or 0 if it cannot be encoded.
	 * @return string JSON text.
	 */
	private function summary( array $input, int $bytes ): string {
		$summary = wp_json_encode(
			array(
				'truncated' => true,
				'bytes'     => $bytes,
				'keys'      => $this->summary_keys( $input ),
			)
		);

		return false === $summary ? '{"truncated":true,"bytes":0,"keys":[]}' : $summary;
	}

	/**
	 * The summary of a refused call's input, held to MAX_BLOCKED_INPUT_BYTES. The key list is cut from the end until the JSON
	 * fits; a cut adds `keys_omitted` (the number of keys left out). With no keys left the summary still has its size. An
	 * update-option call whose option the change log names (OptionRules::logged_name(), the same check the log reads with) also keeps
	 * `option`, so the log still names it; the field counts toward the cap like the keys.
	 *
	 * @param string                  $ability Ability name.
	 * @param array<array-key, mixed> $input   Input as given.
	 * @param int                     $bytes   Original size in bytes of JSON, or 0 if it cannot be encoded.
	 * @return string JSON text.
	 */
	private function blocked_summary( string $ability, array $input, int $bytes ): string {
		$keys   = $this->summary_keys( $input );
		$option = null;
		// An option name is at most 64 characters (OptionRules::valid_name()), so a longer value is not read at all.
		if ( 'steadhand/update-option' === $ability && isset( $input['option'] ) && is_string( $input['option'] ) && strlen( $input['option'] ) <= 64 ) {
			$encoded = wp_json_encode( array( 'option' => $input['option'] ) );
			$option  = false === $encoded ? '' : OptionRules::logged_name( $ability, 'option', $encoded );
		}

		$omit = 0;
		while ( true ) {
			$data = array(
				'truncated' => true,
				'bytes'     => $bytes,
				'keys'      => $keys,
			);
			if ( $omit > 0 ) {
				$data['keys_omitted'] = $omit;
			}
			if ( null !== $option && '' !== $option ) {
				$data['option'] = $option;
			}

			$json = wp_json_encode( $data );
			if ( false === $json ) {
				return '{"truncated":true,"bytes":0,"keys":[]}';
			}
			if ( strlen( $json ) <= self::MAX_BLOCKED_INPUT_BYTES || array() === $keys ) {
				return $json;
			}

			array_pop( $keys );
			++$omit;
		}
	}

	/**
	 * The first MAX_KEYS top-level key names of an input, each redacted and cut to MAX_KEY_BYTES.
	 *
	 * @param array<array-key, mixed> $input Input as given.
	 * @return string[]
	 */
	private function summary_keys( array $input ): array {
		$keys = array();
		foreach ( array_slice( array_keys( $input ), 0, self::MAX_KEYS ) as $key ) {
			$keys[] = PostReader::cut_utf8( Redactor::text( (string) $key ), self::MAX_KEY_BYTES );
		}

		return $keys;
	}

	/**
	 * Redacts every string key of an array, recursively, so that a secret used as a key is not stored. Two keys that
	 * redact to the same text both keep their values: the later one gets #2, #3 and so on. Integer keys are kept.
	 *
	 * @param array<array-key, mixed> $value Redacted input.
	 * @param int                     $depth Current nesting level. Callers leave this at 0.
	 * @return array<array-key, mixed>
	 */
	private function redact_keys( array $value, int $depth = 0 ): array {
		$clean = array();
		foreach ( $value as $key => $child ) {
			if ( is_string( $key ) ) {
				$key = $this->unique_key( $clean, Redactor::text( $key ) );
			} elseif ( array_key_exists( $key, $clean ) ) {
				$key = $this->unique_key( $clean, (string) $key );
			}

			if ( is_array( $child ) ) {
				$child = $depth + 1 > self::MAX_KEY_DEPTH ? '[depth]' : $this->redact_keys( $child, $depth + 1 );
			}

			$clean[ $key ] = $child;
		}

		return $clean;
	}

	/**
	 * Returns the key, or the key with #2, #3 and so on appended, so that it is not already in use.
	 *
	 * @param array<array-key, mixed> $existing Keys already used.
	 * @param string                  $key      Wanted key.
	 * @return string
	 */
	private function unique_key( array $existing, string $key ): string {
		if ( ! array_key_exists( $key, $existing ) ) {
			return $key;
		}

		for ( $n = 2; ; $n++ ) {
			$candidate = $key . '#' . $n;
			if ( ! array_key_exists( $candidate, $existing ) ) {
				return $candidate;
			}
		}
	}

	/**
	 * How many refused calls this user has in the last 24 hours (the daily cap) and in the last minute (the per-minute throttle).
	 * Both counts include the marker rows and read only `blocked` rows; errors and successes are not counted. One statement reads both.
	 *
	 * Returns null when the read fails or a count is not a whole number. The caller then stores the refusal as usual, with no marker row, so
	 * an unreadable count never makes a refusal disappear from the log.
	 *
	 * @param int $user_id Agent user ID.
	 * @return array{day: int, minute: int}|null
	 */
	private function refusal_counts( int $user_id ): ?array {
		global $wpdb;

		$now   = time();
		$table = Schema::table();
		$sql   = "SELECT /* steadhand:log_refusals */ COUNT(*) AS day_total, COUNT(CASE WHEN created_at >= %s THEN 1 END) AS minute_total FROM {$table} WHERE user_id = %d AND result = %s AND created_at >= %s"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is fixed; every value is bound by prepare().

		$rows = CheckedRead::rows(
			$wpdb->prepare( $sql, gmdate( 'Y-m-d H:i:s', $now - MINUTE_IN_SECONDS ), max( 0, $user_id ), Entry::RESULT_BLOCKED, gmdate( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- See the comment above.
		);

		$day    = self::count_column( $rows, 'day_total' );
		$minute = self::count_column( $rows, 'minute_total' );
		if ( null === $day || null === $minute ) {
			return null;
		}

		return array(
			'day'    => $day,
			'minute' => $minute,
		);
	}

	/**
	 * Counts a refused call that the daily cap drops. The call is not stored, and its input is not built or redacted.
	 *
	 * The count lives in one daily marker row per user: a refusal (`blocked`) with the daily message and an input of exactly {"dropped":N}.
	 * Three statements. The window count and the candidate read each read the user's rows in the window; the UPDATE touches one row, by ID:
	 *   1. a checked SELECT of the user's newest candidates in the last 24 hours (MARKER_CANDIDATES), by created_at then id, newest first;
	 *   2. the first candidate that passes the PHP check (below) gets one more dropped call in one UPDATE, whose arithmetic is in SQL and is
	 *      guarded by id, user, result, message and the input shape;
	 *   3. when no candidate is confirmed, or the UPDATE changes no row, this call is the first one dropped in the window: it stores a marker
	 *      with the count 1. So the first refusal past the cap is counted, not stored.
	 *
	 * The guard is the exact message AND the input shape, both checked in PHP. The SQL comparisons are only prefilters: the column's
	 * collation ignores trailing spaces, so a refusal whose message is the daily sentence padded with spaces compares equal in SQL. An agent
	 * can store such a row (a 2,000-byte cut can leave the padding), and PHP rejects it, because it compares the stored message byte for
	 * byte, and the input against an anchored pattern. No refusal can store the daily sentence exactly: a refusal's message is a fixed text,
	 * or a core validation message that ends in fixed words. A candidate that fails the check is passed over.
	 *
	 * Limit: only the MARKER_CANDIDATES newest candidates are read. Newer rows that pass the SQL prefilters (the daily message under the
	 * collation, and the input shape) can hide the real marker, if there are that many. No agent call is known to produce such a row,
	 * because it needs the exact input shape as well as a padded message. Even then the real marker is not seen and one new marker is
	 * inserted; the next call finds that newer marker, so the number of markers stays bounded. The old one keeps its count.
	 * A failed candidate read returns false and nothing is stored: the call is neither counted nor logged.
	 *
	 * Two requests that both find no marker can each insert one. The newer one then takes the counts; the older keeps its count.
	 * The UPDATE uses only functions that MySQL 5.7+ and MariaDB both have (no JSON function).
	 *
	 * @param Entry $entry The refused call that the cap drops.
	 * @return bool True when the call was counted, false when the count could not be written or read.
	 */
	private function count_dropped_refusal( Entry $entry ): bool {
		global $wpdb;

		$table   = Schema::table();
		$user_id = max( 0, $entry->user_id );
		$since   = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$message = self::daily_message();

		// The input's digits start at character 12, after {"dropped":. Every value is bound by prepare(); the table name is fixed.
		$find = "SELECT /* steadhand:log_marker_read */ id, message, input FROM {$table} WHERE user_id = %d AND result = %s AND message = %s AND created_at >= %s AND input REGEXP '^[{]\"dropped\":[0-9]+[}]$' ORDER BY created_at DESC, id DESC LIMIT %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- See the comment above.
		$rows = CheckedRead::rows(
			$wpdb->prepare( $find, $user_id, Entry::RESULT_BLOCKED, $message, $since, self::MARKER_CANDIDATES ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- See the comment above.
		);
		if ( null === $rows ) {
			return false;
		}

		$update = "UPDATE /* steadhand:log_dropped */ {$table} SET input = CONCAT('{\"dropped\":', CAST(CAST(SUBSTRING(input, 12, CHAR_LENGTH(input) - 12) AS UNSIGNED) + 1 AS CHAR), '}') WHERE id = %d AND user_id = %d AND result = %s AND message = %s AND input REGEXP '^[{]\"dropped\":[0-9]+[}]$'"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- See the comment above.

		foreach ( $rows as $row ) {
			$id    = (string) ( $row['id'] ?? '' );
			$text  = $row['message'] ?? null;
			$input = $row['input'] ?? null;

			// The exact message, byte for byte, and the exact shape. Anything else is a decoy and is passed over.
			if ( 1 !== preg_match( '/\A[1-9][0-9]*\z/', $id ) || $text !== $message || ! is_string( $input ) || 1 !== preg_match( '/\A\{"dropped":[0-9]+\}\z/', $input ) ) {
				continue;
			}

			$changed = $this->quietly(
				static fn(): mixed => $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One conditional update of one change-log row; the statement is prepared below.
					$wpdb->prepare( $update, (int) $id, $user_id, Entry::RESULT_BLOCKED, $message ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- See the comment above.
				)
			);

			if ( false === $changed ) {
				return false;
			}
			if ( 1 === (int) $changed ) {
				return true;
			}

			// The confirmed row changed nothing (it went away between the two statements): the marker is started again below.
			break;
		}

		$marker = new Entry(
			$entry->user_id,
			$entry->agent_label,
			$entry->ability,
			Entry::RESULT_BLOCKED,
			self::daily_text()
		);

		return $this->store( $marker, '{"dropped":1}' );
	}

	/**
	 * The text of the daily marker row, as the translators see it.
	 *
	 * @return string
	 */
	private static function daily_text(): string {
		/* translators: Message stored in the change log for a user past the daily limit of logged refused calls. Further refused calls are counted, not logged. */
		return __( 'This user reached the daily limit of logged refused calls. Further refused calls are counted here and not logged.', 'steadhand' );
	}

	/**
	 * The daily message as it is stored: redacted and capped the way row() stores every message. The UPDATE in count_dropped_refusal()
	 * compares against this value, so the two must stay the same.
	 *
	 * @return string
	 */
	private static function daily_message(): string {
		return PostReader::cut_utf8( Redactor::text( self::daily_text() ), self::MAX_MESSAGE_BYTES );
	}

	/**
	 * Deletes entries past retention, in batches, at most once a day. The snapshots table (SnapshotStore) is pruned in the same
	 * pass with the same cutoff, so a saved state is never kept longer than the log entry it belongs to.
	 *
	 * Each table is pruned in batches of PRUNE_BATCH rows until a batch comes back short, which means nothing old is left, or
	 * until PRUNE_MAX_BATCHES batches have run. Only a pass in which both tables ended on a short batch records the day's
	 * prune. If a budget ran out, nothing is recorded, so the next write prunes again. A table that cannot be pruned (for
	 * example, one that does not exist) counts as done, so it is not retried on every write. Never fails the call that
	 * triggered it.
	 */
	private function prune_if_due(): void {
		try {
			$now = time();
			if ( (int) get_option( self::PRUNE_OPTION, 0 ) > $now - DAY_IN_SECONDS ) {
				return;
			}

			$cutoff = gmdate( 'Y-m-d H:i:s', $now - $this->retention_days() * DAY_IN_SECONDS );

			// Both are run, not short-circuited, so the snapshots are pruned even when the log's budget ran out.
			$log_done       = $this->prune_table( Schema::table(), $cutoff );
			$snapshots_done = $this->prune_table( Schema::snapshots_table(), $cutoff );

			if ( $log_done && $snapshots_done ) {
				update_option( self::PRUNE_OPTION, $now, false );
			}
		} catch ( \Throwable ) {
			// Deliberately ignored: pruning is best effort and the entry is already stored.
			return;
		}
	}

	/**
	 * Deletes rows of one table created before the cutoff, in bounded batches.
	 *
	 * @param string $table  Fixed table name (Schema::table() or Schema::snapshots_table()).
	 * @param string $cutoff Cutoff, UTC 'Y-m-d H:i:s'. Rows created before it are deleted; newer rows never are.
	 * @return bool True when a batch came back short (nothing old is left), false when the budget ran out.
	 */
	private function prune_table( string $table, string $cutoff ): bool {
		global $wpdb;

		$batch = $this->prune_batch;

		for ( $i = 0; $i < $this->prune_max_batches; $i++ ) {
			$deleted = $this->quietly(
				static fn(): mixed => $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A bounded delete on the change log or the snapshots.
					// The table name is fixed (see Schema::table() and Schema::snapshots_table()); every value is bound by prepare().
					$wpdb->prepare(
						"DELETE FROM {$table} WHERE created_at < %s ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- See the comment above.
						$cutoff,
						$batch
					)
				)
			);

			// A short batch means nothing old is left. A failed delete also counts as short, so it is not retried on every write.
			if ( (int) $deleted < $batch ) {
				return true;
			}
		}

		// The budget ran out with old rows possibly left. Nothing is recorded, so the next write continues.
		return false;
	}

	/**
	 * Days to keep entries. The filter may change it; anything that is not a whole number of at least 1 falls back to
	 * the default, and the result is capped.
	 *
	 * @return int
	 */
	private function retention_days(): int {
		try {
			$days = apply_filters( 'steadhand_log_retention_days', self::RETENTION_DAYS );
		} catch ( \Throwable ) {
			return self::RETENTION_DAYS;
		}

		if ( is_string( $days ) && 1 === preg_match( '/^\d+\z/', $days ) ) {
			$days = (int) $days;
		}

		if ( ! is_int( $days ) || $days < 1 ) {
			return self::RETENTION_DAYS;
		}

		return min( $days, self::MAX_RETENTION_DAYS );
	}

	/**
	 * Reads one page of an agent's own entries, newest first. Never returns the stored input.
	 *
	 * Filters are checked before any query runs. An unknown result, a malformed ability or a malformed date returns an
	 * empty result rather than a wider one. If the table cannot be read, returns steadhand_log_unavailable rather than an
	 * empty result, so an unreadable log is never reported as an empty one.
	 *
	 * @param int                  $user_id  The agent whose entries to read. Only its rows are returned.
	 * @param array<string, mixed> $filters  Optional: result, ability, after and before (UTC 'Y-m-d H:i:s', inclusive).
	 * @param int                  $page     Page number, from 1.
	 * @param int                  $per_page Entries per page, 1 to 50.
	 * @return array{items: array<int, array<string, mixed>>, total: int}|\WP_Error
	 */
	public function query( int $user_id, array $filters, int $page, int $per_page ): array|\WP_Error {
		return $this->page_of( max( 0, $user_id ), $filters, $page, $per_page, false );
	}

	/**
	 * Reads one page of the change log across all users, newest first, for the admin log screen. Never returns the stored
	 * input.
	 *
	 * For the admin screen only. The CALLER must have checked manage_options: this method does not check it, and it returns
	 * every user's rows. The filters are those of query(), and a user_id filter (an integer above 0) narrows to one user. The
	 * same rule applies: a malformed filter, including a user_id that is not above 0, returns the empty result, never a wider
	 * one. Each item also carries user_id and agent_label. If the table is not ready, or cannot be read, returns
	 * steadhand_log_unavailable.
	 *
	 * @param array<string, mixed> $filters  Optional: result, ability, after, before (UTC 'Y-m-d H:i:s', inclusive) and user_id.
	 * @param int                  $page     Page number, from 1.
	 * @param int                  $per_page Entries per page, 1 to 50.
	 * @return array{items: array<int, array<string, mixed>>, total: int}|\WP_Error
	 */
	public function query_all( array $filters, int $page, int $per_page ): array|\WP_Error {
		if ( ! Schema::ready() ) {
			return $this->unavailable();
		}

		return $this->page_of( null, $filters, $page, $per_page, true );
	}

	/**
	 * Reads one change-log row by ID, for any user, with the stored input. For the admin log screen only: the CALLER must have
	 * checked manage_options. Returns null for a missing row, when the table is not ready, when the read did not run cleanly, and
	 * when the row returned is not the one asked for. The row has the same PHP types typed() gives a new entry. Never throws.
	 *
	 * @param int $id Row ID.
	 * @return array<string, mixed>|null
	 */
	public function find_any( int $id ): ?array {
		global $wpdb;

		try {
			if ( $id <= 0 || ! Schema::ready() ) {
				return null;
			}

			$table = Schema::table();
			$sql   = "SELECT /* steadhand:log_row */ * FROM {$table} WHERE id = %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is fixed; every value is bound by prepare().
			$row   = $this->one_row( CheckedRead::rows( $wpdb->prepare( $sql, $id ) ), $id, null ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- See the comment above.

			return null !== $row ? $this->typed( $id, $row ) : null;
		} catch ( \Throwable ) {
			return null;
		}
	}

	/**
	 * The distinct user IDs that appear in the change log, ascending, at most 200, as integers. User 0 (no user) is not
	 * listed. For the admin log screen only: the CALLER must have checked manage_options. Returns an empty array on any
	 * failure, including a table that is not ready.
	 *
	 * @return int[]
	 */
	public function users(): array {
		global $wpdb;

		try {
			if ( ! Schema::ready() ) {
				return array();
			}

			$table = Schema::table();
			$sql   = "SELECT /* steadhand:log_users */ DISTINCT user_id FROM {$table} WHERE user_id > %d ORDER BY user_id ASC LIMIT %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is fixed; every value is bound by prepare().
			$rows  = CheckedRead::rows( $wpdb->prepare( $sql, 0, 200 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- See the comment above.

			// A failed read is an empty list. A value that is not a positive whole number is skipped.
			if ( null === $rows ) {
				return array();
			}

			$ids = array();
			foreach ( $rows as $row ) {
				$value = (string) ( $row['user_id'] ?? '' );
				if ( 1 === preg_match( '/^[1-9][0-9]*\z/', $value ) ) {
					$ids[] = (int) $value;
				}
			}

			return $ids;
		} catch ( \Throwable ) {
			return array();
		}
	}

	/**
	 * Runs the filtered, paged read behind query() and query_all(). Filters are checked before any query runs. Both the count and
	 * the page are checked reads: a read that did not run cleanly, or a page row without every selected column, returns
	 * steadhand_log_unavailable. Only a clean count of 0 returns the empty result.
	 *
	 * @param int|null             $user_id   The user whose rows to read, or null for every user.
	 * @param array<string, mixed> $filters   Filters, as query() describes them. user_id is read only when $all_users is true.
	 * @param int                  $page      Page number, from 1.
	 * @param int                  $per_page  Entries per page, 1 to 50.
	 * @param bool                 $all_users True for query_all(): adds user_id and agent_label to each item.
	 * @return array{items: array<int, array<string, mixed>>, total: int}|\WP_Error
	 */
	private function page_of( ?int $user_id, array $filters, int $page, int $per_page, bool $all_users ): array|\WP_Error {
		global $wpdb;

		$none = array(
			'items' => array(),
			'total' => 0,
		);

		// The first clause is always bound (1 = 1), so prepare() has a placeholder to bind whatever the filters are.
		$where = array( '1 = %d' );
		$args  = array( 1 );
		if ( null !== $user_id ) {
			$where[] = 'user_id = %d';
			$args[]  = $user_id;
		}

		if ( $all_users && isset( $filters['user_id'] ) ) {
			if ( ! is_int( $filters['user_id'] ) || $filters['user_id'] < 1 ) {
				return $none;
			}
			$where[] = 'user_id = %d';
			$args[]  = $filters['user_id'];
		}

		if ( isset( $filters['result'] ) ) {
			if ( ! in_array( $filters['result'], self::RESULTS, true ) ) {
				return $none;
			}
			$where[] = 'result = %s';
			$args[]  = (string) $filters['result'];
		}

		if ( isset( $filters['ability'] ) ) {
			if ( 1 !== preg_match( self::ABILITY_PATTERN, (string) $filters['ability'] ) ) {
				return $none;
			}
			$where[] = 'ability = %s';
			$args[]  = (string) $filters['ability'];
		}

		$bounds = array(
			'after'  => 'created_at >= %s',
			'before' => 'created_at <= %s',
		);
		foreach ( $bounds as $key => $clause ) {
			if ( ! isset( $filters[ $key ] ) ) {
				continue;
			}
			if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', (string) $filters[ $key ] ) ) {
				return $none;
			}
			$where[] = $clause;
			$args[]  = (string) $filters[ $key ];
		}

		$table     = Schema::table();
		$per_page  = min( 50, max( 1, $per_page ) );
		$page      = max( 1, $page );
		$offset    = ( $page - 1 ) * $per_page;
		$condition = implode( ' AND ', $where );
		// The input is loaded only for an update-option entry on an option, which is the one kind whose name is read from it. The CASE is a
		// fixed literal: nothing from the input or the caller reaches the statement.
		$columns = "id, created_at, ability, object_type, object_id, result, message, guardrail_notes, undoable, undone_by, CASE WHEN ability = 'steadhand/update-option' AND object_type = 'option' THEN input ELSE '' END AS input";
		if ( $all_users ) {
			$columns .= ', user_id, agent_label';
		}

		return $this->quietly(
			function () use ( $wpdb, $table, $condition, $args, $per_page, $offset, $columns, $all_users ): array|\WP_Error {
				// The table name and the clause text are fixed strings built only from the fragments above. Every value is
				// bound by prepare() through $args, so the placeholders are in $condition, not in these literals.
				$count_sql = "SELECT /* steadhand:log_page_count */ COUNT(*) AS total FROM {$table} WHERE {$condition}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- See the comment above.
				$total     = self::single_total(
					CheckedRead::rows(
						$wpdb->prepare( $count_sql, ...$args ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The clause is built from fixed fragments; every value is bound by prepare().
					)
				);
				if ( null === $total ) {
					return $this->unavailable();
				}

				// Only a count that was read cleanly can say the log is empty.
				if ( 0 === $total ) {
					return array(
						'items' => array(),
						'total' => 0,
					);
				}

				$page_sql = "SELECT /* steadhand:log_page */ {$columns} FROM {$table} WHERE {$condition} ORDER BY id DESC LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- See the comment above.
				$rows     = CheckedRead::rows(
					$wpdb->prepare( $page_sql, ...array_merge( $args, array( $per_page, $offset ) ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- See the comment above.
				);
				if ( null === $rows || ! self::has_columns( $rows, $all_users ) ) {
					return $this->unavailable();
				}

				$items   = array();
				$allowed = null;
				foreach ( (array) $rows as $row ) {
					// The allowlist is read at most once for the page, and only when a row needs it.
					$name = '';
					if ( 'steadhand/update-option' === $row['ability'] && 'option' === $row['object_type'] ) {
						$allowed ??= OptionRules::allowed();
						$name      = OptionRules::logged_name( (string) $row['ability'], (string) $row['object_type'], (string) $row['input'], $allowed );
					}

					$item = array(
						'id'              => (int) $row['id'],
						'created_at'      => (string) $row['created_at'],
						'ability'         => (string) $row['ability'],
						'object_type'     => (string) $row['object_type'],
						'object_id'       => (int) $row['object_id'],
						'result'          => (string) $row['result'],
						'message'         => (string) $row['message'],
						'guardrail_notes' => (string) $row['guardrail_notes'],
						'undoable'        => (bool) (int) $row['undoable'],
						'undone_by'       => (int) $row['undone_by'],
						'object_name'     => $name,
					);
					if ( $all_users ) {
						$item['user_id']     = (int) $row['user_id'];
						$item['agent_label'] = (string) $row['agent_label'];
					}
					$items[] = $item;
				}

				return array(
					'items' => $items,
					'total' => $total,
				);
			}
		);
	}

	/**
	 * Whether every row of a page has every column the page selected. A row without one of them did not come from this
	 * statement, so the page is not used. user_id and agent_label are checked only for query_all(), which selects them.
	 *
	 * @param array<int, array<string, mixed>> $rows      The rows from CheckedRead::rows().
	 * @param bool                             $all_users True when the page selected user_id and agent_label.
	 * @return bool
	 */
	private static function has_columns( array $rows, bool $all_users ): bool {
		$keys = array( 'id', 'created_at', 'ability', 'object_type', 'object_id', 'result', 'message', 'guardrail_notes', 'undoable', 'undone_by', 'input' );
		if ( $all_users ) {
			$keys = array_merge( $keys, array( 'user_id', 'agent_label' ) );
		}

		foreach ( $rows as $row ) {
			foreach ( $keys as $key ) {
				if ( ! array_key_exists( $key, $row ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * The error for a read of the change log that the database did not complete.
	 *
	 * @return \WP_Error
	 */
	private function unavailable(): \WP_Error {
		return new \WP_Error(
			'steadhand_log_unavailable',
			__( 'The change log could not be read. Check the site error log, or deactivate and reactivate Steadhand to recreate its table.', 'steadhand' ),
			array( 'status' => 503 )
		);
	}

	/**
	 * Runs a database call with error output suppressed, so a failure cannot print SQL into an MCP response. The
	 * previous setting is restored either way.
	 *
	 * @param callable $work The database call.
	 * @return mixed What the call returned.
	 */
	private function quietly( callable $work ): mixed {
		global $wpdb;

		$previous = $wpdb->suppress_errors( true );
		try {
			return $work();
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}
}
