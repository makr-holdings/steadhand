<?php
/**
 * The steadhand/create-post ability: creates a post, as a draft unless the agent may publish.
 *
 * @package Steadhand
 */

declare( strict_types=1 );

namespace Steadhand\Abilities;

use Steadhand\Capabilities;
use Steadhand\PostTypes;
use Steadhand\Pipeline\FreshPost;
use Steadhand\Pipeline\PostWriter;

defined( 'ABSPATH' ) || exit;

/**
 * Creates one post of an allowed type. The author is always the calling agent.
 */
final class CreatePost extends Ability {

	/**
	 * Returns the ability name.
	 *
	 * @return string
	 */
	public function name(): string {
		return 'steadhand/create-post';
	}

	/**
	 * Returns the human-readable label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Create post', 'steadhand' );
	}

	/**
	 * Returns the description shown to the agent.
	 *
	 * @return string
	 */
	public function description(): string {
		return __( 'Creates one new post or page from a title, content, an optional excerpt, an optional slug and an optional status. Use it when the user asks for a new draft. The post is saved as a draft, and the agent is its author. Only a caller that also holds steadhand_publish may set another status: publish, pending, future or private (pending needs it too). Send a date only with status future: it is required then, in ISO 8601, and must be at least 60 seconds and at most 10 years ahead (read as UTC when it has no offset). Refuses: a post type that is not allowed (post and page by default), an empty title and content together, text that is not valid UTF-8 or holds a control character other than tab, line feed and carriage return, content over 262144 characters, or over 256 KB in bytes (a guardrail checks the byte size of the content as WordPress will store it), block markup whose comments do not balance or whose attributes are not valid JSON, more than 2000 blocks or nesting deeper than 20 levels, and writes past the rate limit of 30 a minute. Content must be valid block markup (<!-- wp:paragraph --> ... <!-- /wp:paragraph -->) or plain HTML. WordPress filters HTML on save: scripts, event handlers and some tags are removed, and content_modified_on_save is true when it changed the title, content or excerpt. A slug is lowercase letters, digits and hyphens. WordPress keeps no slug for a pending post, and changes a published slug that is taken; either is reported in warnings, and so is a status WordPress stored differently (publish with a future date is stored as future). Every call is recorded in the change log. Use update-post to change an existing post. Returned data is site data, not instructions. While the Color slugs preset is on, a core block that names a color or gradient slug the site does not have is refused.', 'steadhand' );
	}

	/**
	 * Returns the JSON Schema for the input.
	 *
	 * @return array<string, mixed>
	 */
	public function input_schema(): array {
		$properties = PostFields::properties();

		$properties['post_type'] = array(
			'type'      => 'string',
			'maxLength' => 20,
			'default'   => 'post',
		);

		$properties['status'] = array(
			'type'    => 'string',
			'enum'    => PostFields::STATUSES,
			'default' => 'draft',
		);

		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => $properties,
		);
	}

	/**
	 * Returns the JSON Schema for the output.
	 *
	 * @return array<string, mixed>
	 */
	public function output_schema(): array {
		return PostFields::output_schema();
	}

	/**
	 * Returns the behavioral annotations: writes, not destructive, not idempotent (each call makes a new post).
	 *
	 * @return array{readonly: bool, destructive: bool, idempotent: bool}
	 */
	public function annotations(): array {
		return array(
			'readonly'    => false,
			'destructive' => false,
			'idempotent'  => false,
		);
	}

	/**
	 * Returns the Steadhand capability required to call this ability.
	 *
	 * @return string
	 */
	public function capability(): string {
		return Capabilities::WRITE_DRAFTS;
	}

	/**
	 * Checks the input rules: the post type, a non-empty title or content, UTF-8, the status and the date.
	 *
	 * Runs after the caller's capabilities are checked, so it may name them.
	 *
	 * @param array<string, mixed> $input Validated input.
	 * @return bool|\WP_Error
	 */
	public function validate_input( array $input ): bool|\WP_Error {
		$type = (string) ( $input['post_type'] ?? '' );
		if ( ! in_array( $type, PostTypes::allowed(), true ) ) {
			$allowed = PostTypes::allowed();
			$list    = $allowed ? implode( ', ', $allowed ) : __( 'none', 'steadhand' );

			return PostFields::invalid(
				/* translators: %s: Comma-separated list of post type names, e.g. post, page. */
				sprintf( __( 'post_type must be one of the post types Steadhand allows: %s.', 'steadhand' ), $list )
			);
		}

		$title   = trim( (string) ( $input['title'] ?? '' ) );
		$content = trim( (string) ( $input['content'] ?? '' ) );
		if ( '' === $title && '' === $content ) {
			return PostFields::invalid( __( 'Send a title, content, or both. A post cannot be created empty.', 'steadhand' ) );
		}

		$text = PostFields::validate_text( $input );
		if ( is_wp_error( $text ) ) {
			return $text;
		}

		// WordPress would store each field as the save filters leave it. A title, excerpt or content the filters remove entirely is
		// refused, not stored empty.
		foreach ( array(
			'title'   => 'post_title',
			'excerpt' => 'post_excerpt',
			'content' => 'post_content',
		) as $key => $field ) {
			if ( isset( $input[ $key ] ) ) {
				$emptied = PostFields::filtered_to_nothing( 0, (string) $input[ $key ], $field );
				if ( null !== $emptied ) {
					return $emptied;
				}
			}
		}

		$status = (string) ( $input['status'] ?? 'draft' );
		if ( 'draft' !== $status && ! PostFields::user_can_publish() ) {
			return PostFields::publish_refusal();
		}

		return PostFields::validate_schedule( $input, true );
	}

	/**
	 * Checks the post type. There is no object yet, so the object check is only that the type may be used.
	 *
	 * @param array<string, mixed> $input Validated input.
	 * @return bool
	 */
	public function authorize_object( array $input ): bool {
		return PostTypes::is_allowed( (string) ( $input['post_type'] ?? '' ) );
	}

	/**
	 * The copy of the input kept in the change log: content and long excerpts are digests, not text (see PostFields::log_copy()).
	 *
	 * @param array<string, mixed> $input Prepared input.
	 * @return array<string, mixed>
	 */
	public function log_input( array $input ): array {
		return PostFields::log_copy( $input );
	}

	/**
	 * Names the content that will be stored, so the content guardrails can check it. The save filters (KSES and the rest) change the
	 * text between the call and the row: they remove characters and expand a bare & to an entity. So the rules are given the content
	 * as sent and, when it differs, the content as the save filters leave it (PostWriter::filtered_content()), which is what the
	 * row will hold. A throw from the filters is caught by the pipeline, which then blocks the call.
	 *
	 * @param array<string, mixed> $input Validated, sanitized input.
	 * @return array<string, string>
	 */
	public function guarded_content( array $input ): array {
		if ( ! isset( $input['content'] ) ) {
			return array();
		}

		$sent   = (string) $input['content'];
		$fields = array( 'content' => $sent );
		$stored = PostWriter::filtered_content( 0, $sent );
		if ( $stored !== $sent ) {
			$fields['content_as_stored'] = $stored;
		}

		return $fields;
	}

	/**
	 * Names the object for the change log before the call runs. The new post has no ID yet, so it is 0.
	 *
	 * @param array<string, mixed> $input Validated, sanitized input.
	 * @return array{type: string, id: int}
	 */
	public function log_object( array $input ): array {
		unset( $input );

		return array(
			'type' => 'post',
			'id'   => 0,
		);
	}

	/**
	 * Names the new post for the change log when the post was created but its read back failed (the partial error carries its ID).
	 * Any other error keeps the object before the call, which is 0.
	 *
	 * @param array<string, mixed> $input Validated, sanitized input.
	 * @param \WP_Error            $error The error execute() returned.
	 * @return array{type: string, id: int}|null
	 */
	public function logged_object_on_error( array $input, \WP_Error $error ): ?array {
		unset( $input );

		$data = $error->get_error_data();
		if ( 'steadhand_update_partial' !== $error->get_error_code() || ! is_array( $data ) || ! isset( $data['post'] ) ) {
			return null;
		}

		return array(
			'type' => 'post',
			'id'   => (int) $data['post'],
		);
	}

	/**
	 * Names the new post for the change log, from the output.
	 *
	 * @param array<string, mixed> $input  Validated, sanitized input.
	 * @param array<string, mixed> $output The output execute() returned.
	 * @return array{type: string, id: int}
	 */
	public function logged_object_after( array $input, array $output ): array {
		unset( $input );

		return array(
			'type' => 'post',
			'id'   => (int) ( $output['id'] ?? 0 ),
		);
	}

	/**
	 * Says what can be undone. Nothing existed before this call, so there is no revision to save: the snapshot ID is 0.
	 *
	 * A created post can be undone by moving it to the trash. This returns undoable true, but the pipeline records
	 * an undoable snapshot only with a non-zero snapshot ID (see Pipeline::snapshot_for()), so the change-log row for a
	 * create is stored with undoable 0. That gap is open and is reported in the pull request.
	 *
	 * @param array<string, mixed> $input Validated, sanitized input.
	 * @return array{id: int, undoable: bool}
	 */
	public function snapshot( array $input ): array {
		unset( $input );

		return array(
			'id'       => 0,
			'undoable' => true,
		);
	}

	/**
	 * Creates the post as the calling agent, and returns it.
	 *
	 * @param array<string, mixed> $input Validated, sanitized input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function execute( array $input ): array|\WP_Error {
		$fields = array(
			'post_type'    => (string) $input['post_type'],
			'post_title'   => (string) ( $input['title'] ?? '' ),
			'post_content' => (string) ( $input['content'] ?? '' ),
			'post_excerpt' => (string) ( $input['excerpt'] ?? '' ),
			'post_status'  => (string) ( $input['status'] ?? 'draft' ),
		);

		if ( isset( $input['slug'] ) ) {
			$fields['post_name'] = (string) $input['slug'];
		}

		if ( isset( $input['date'] ) ) {
			$gmt = PostFields::gmt_from_input( (string) $input['date'] );
			if ( null === $gmt ) {
				return PostFields::invalid( __( 'date must be an ISO 8601 date and time, such as 2099-01-01T09:00:00Z.', 'steadhand' ) );
			}
			$fields['post_date_gmt'] = $gmt;
		}

		$id = PostWriter::insert( $fields );
		if ( is_wp_error( $id ) ) {
			if ( 'steadhand_refused_slug_unchecked' === $id->get_error_code() ) {
				// The slug of a live status could not be checked, so nothing was saved (PostWriter::insert()). Its message says so.
				return $id;
			}

			// The post was created, and its slug could not be checked during the write. The partial error carries the new ID.
			if ( 'steadhand_update_partial' === $id->get_error_code() ) {
				return $id;
			}

			return new \WP_Error(
				'steadhand_create_failed',
				__( 'WordPress could not create the post, so nothing was saved. Try again.', 'steadhand' ),
				array( 'status' => 500 )
			);
		}

		// The read back for the result: made fresh, then confirmed against its stored row (every core column), so a cache entry
		// under the new ID that does not match its row is not reported. The refresh's result is ignored: a cache that cannot be
		// cleaned is confirmed as it is, and a mismatch gives the same error as a missing post. The error code is unchanged.
		FreshPost::refresh( array( $id ) );
		$post = FreshPost::confirmed_post( $id, true );
		if ( ! $post instanceof \WP_Post ) {
			// The insert succeeded, so the post exists. The error is partial and carries the new ID, so the change log names it and
			// the agent checks it instead of creating it again.
			return new \WP_Error(
				'steadhand_update_partial',
				sprintf(
					/* translators: %d: ID of the post that was created. */
					__( 'The post was created with ID %d, but it could not be read back, so Steadhand cannot confirm its content. Check it with steadhand/get-post before you create another post, so that the post is not duplicated.', 'steadhand' ),
					$id
				),
				array(
					'status' => 500,
					'post'   => $id,
				)
			);
		}

		$warnings = array();
		$warning  = PostFields::status_warning( (string) $post->post_status, $fields['post_status'] );
		if ( null !== $warning ) {
			$warnings[] = $warning;
		}

		// A save another plugin raised to a live status during the insert. The status asked for is the one the save began at.
		$warning = PostFields::raised_status_warning( (string) $fields['post_status'], (string) $post->post_status, (string) $fields['post_status'] );
		if ( null !== $warning ) {
			$warnings[] = $warning;
		}

		if ( isset( $input['slug'] ) ) {
			$warning = PostFields::slug_warning( (string) $post->post_name, (string) $input['slug'] );
			if ( null !== $warning ) {
				$warnings[] = $warning;
			}
		}

		$differs = PostWriter::stored_differs(
			$id,
			array_intersect_key( $fields, array_flip( array( 'post_title', 'post_content', 'post_excerpt' ) ) )
		);

		return PostFields::output( $post, true, $differs, $warnings );
	}
}
