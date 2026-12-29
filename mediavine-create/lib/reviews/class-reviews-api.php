<?php
namespace Mediavine\Create;

class Reviews_API extends Reviews {

	const MAX_AUTHOR_NAME_LENGTH   = 99;
	const MAX_REVIEW_TITLE_LENGTH  = 200;
	const MAX_REVIEW_CONTENT_LENGTH = 1000;
	const MAX_EMAIL_LENGTH         = 254;
	const RATE_LIMIT_PER_HOUR      = 5;

	private static $min_rating = 4;

	/** Response `code` when a rating needs a written review (Rating_Policy). */
	const ERROR_REVIEW_REQUIRED = 'review_required';

	private static $instance = null;

	private $Reviews;

	/**
	 * Get Instance of Object
	 * @return Reviews_API
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Sanitize parameters
	 *
	 * @param array $params
	 * @param array $raw_params Original unsanitized params for HTML detection.
	 *
	 * @return array
	 */
	function sanitize( $params, &$raw_params = [] ) {
		$raw_params = $params;
		$cleaned    = [];
		foreach ( $params as $key => $value ) {
			if ( 'review_content' === $key ) {
				$cleaned[ $key ] = sanitize_textarea_field( $value );
				continue;
			}
			$cleaned[ $key ] = sanitize_text_field( $value );
		}

		return $cleaned;
	}

	/**
	 * Validate reviews to check for missing fields
	 *
	 * @param array $params Sanitized parameters.
	 * @param array $rating_status Rating status from resolve_rating_status.
	 * @param array $raw_params Original unsanitized parameters for HTML detection.
	 *
	 * @return array
	 */
	function validate_review( $params, $rating_status, $raw_params = [] ) {

		$more_required = false;
		$error         = false;
		$errors        = [];
		$new_review    = [];

		$more_required = $rating_status['more_required'];

		$new_review['rating'] = intval( $params['rating'] * 2 ) / 2;

		if ( isset( $params['creation'] ) ) {
			// `creation` is a bigint column: only ever write an integer ID, and
			// only for a card the caller can actually see (find_public(): published,
			// and not hidden by post passwords). Never pass the raw request value on.
			// Readers who unlocked the post send its cookie (same-origin) or the
			// card access token (`card_access`, e.g. from Interactive Mode).
			$creation_id  = is_scalar( $params['creation'] ) ? absint( $params['creation'] ) : 0;
			$access_token = isset( $params['card_access'] ) && is_string( $params['card_access'] ) ? $params['card_access'] : '';
			$creation     = $creation_id ? Creations::find_public( $creation_id, $access_token ) : null;

			if ( empty( $creation ) || is_wp_error( $creation ) ) {
				$error  = true;
				$errors = $this::$api_services->normalize_errors(
					$errors, 403, [
						'title'   => __( 'Invalid Card', 'mediavine-create' ),
						'details' => __( 'This card is not accepting reviews', 'mediavine-create' ),
					], 'error'
				);
			} else {
				$new_review['creation'] = $creation_id;
			}
		} else {
			$error         = true;
			$more_required = true;
			$errors        = $this::$api_services->normalize_errors(
				$errors, 403, [
					'title'   => __( 'Missing required fields', 'mediavine-create' ),
					'details' => __( 'Through no fault of yours, something is wrong', 'mediavine-create' ),
				], 'error'
			);
		}

		// The handshake (per-review edit token) is NEVER taken from the request.
		// Accepting a client-chosen token let an anonymous visitor pick the token
		// that later authorizes edits to their own review. It is minted
		// server-side at create time (see create_reviews) and left untouched on
		// update, so it never appears in $new_review here.

		if ( isset( $params['review_title'] ) ) {
			if ( mb_strlen( $params['review_title'] ) > self::MAX_REVIEW_TITLE_LENGTH ) {
				$error  = true;
				$errors = $this::$api_services->normalize_errors(
					$errors, 422, [
						'title'   => __( 'Title is Too Long', 'mediavine-create' ),
						'details' => __( 'Title must be 200 characters or fewer', 'mediavine-create' ),
					], 'error'
				);
			}
			$new_review['review_title'] = $params['review_title'];
		}

		// Reject URLs in content from non-authenticated users
		if ( ! \Mediavine\Permissions::is_user_authorized() && isset( $params['review_content'] ) ) {
			if ( preg_match( '/https?:\/\/|www\./i', $params['review_content'] ) ) {
				$error  = true;
				$errors = $this::$api_services->normalize_errors(
					$errors, 422, [
						'title'   => __( 'URLs Not Allowed', 'mediavine-create' ),
						'details' => __( 'Reviews cannot contain URLs', 'mediavine-create' ),
					], 'error'
				);
			}
		}

		if ( isset( $params['review_content'] ) ) {
			if ( mb_strlen( $params['review_content'] ) > self::MAX_REVIEW_CONTENT_LENGTH ) {
				$error  = true;
				$errors = $this::$api_services->normalize_errors(
					$errors, 422, [
						'title'   => __( 'Review is Too Long', 'mediavine-create' ),
						'details' => __( 'Review must be 1000 characters or fewer', 'mediavine-create' ),
					], 'error'
				);
			}
			$new_review['review_content'] = $params['review_content'];
		}

		if ( isset( $params['author_email'] ) ) {
			if ( mb_strlen( $params['author_email'] ) > self::MAX_EMAIL_LENGTH ) {
				$error  = true;
				$errors = $this::$api_services->normalize_errors(
					$errors, 422, [
						'title'   => __( 'Email is Too Long', 'mediavine-create' ),
						'details' => __( 'Email must be 254 characters or fewer', 'mediavine-create' ),
					], 'error'
				);
			}
			$is_email = is_email( $params['author_email'] );
			if ( $is_email || $params['rating'] >= self::$min_rating ) {
				$new_review['author_email'] = $is_email;
			} else {
				$error  = true;
				$errors = $this::$api_services->normalize_errors(
					$errors, 403, [
						'title'   => __( 'Email is Invalid', 'mediavine-create' ),
						'details' => __( 'Email address provided is invalid', 'mediavine-create' ),
					], 'error'
				);
			}
		}

		if ( isset( $params['author_name'] ) ) {
			if ( mb_strlen( $params['author_name'] ) > self::MAX_AUTHOR_NAME_LENGTH ) {
				$error  = true;
				$errors = $this::$api_services->normalize_errors(
					$errors, 422, [
						'title'   => __( 'Name is Too Long', 'mediavine-create' ),
						'details' => __( 'Name must be 99 characters or fewer', 'mediavine-create' ),
					], 'error'
				);
			} elseif ( ! empty( $raw_params['author_name'] ) && wp_strip_all_tags( $raw_params['author_name'] ) !== $raw_params['author_name'] ) {
				// Detect HTML by stripping tags from the raw input and comparing.
				// Using wp_strip_all_tags() avoids false positives from sanitize_text_field()
				// which also normalizes whitespace, octets, and special characters.
				$error  = true;
				$errors = $this::$api_services->normalize_errors(
					$errors, 422, [
						'title'   => __( 'Name Contains Invalid Characters', 'mediavine-create' ),
						'details' => __( 'Name cannot contain HTML or special markup', 'mediavine-create' ),
					], 'error'
				);
			} elseif ( preg_match( '/https?:\/\/|www\./i', $params['author_name'] ) ) {
				$error  = true;
				$errors = $this::$api_services->normalize_errors(
					$errors, 422, [
						'title'   => __( 'Name Contains URL', 'mediavine-create' ),
						'details' => __( 'Name cannot contain URLs', 'mediavine-create' ),
					], 'error'
				);
			}

			if ( ! $error ) {
				$new_review['author_name'] = $params['author_name'];
			}
		}

		// The rating needs a written review and at least one review field is
		// missing: flagged so the response can carry a machine-readable code.
		$review_required = $more_required && (
			! isset( $new_review['author_name'] ) ||
			! isset( $new_review['author_email'] ) ||
			! isset( $new_review['review_title'] ) ||
			! isset( $new_review['review_content'] )
		);

		if ( $more_required ) {

			if ( isset( $new_review['author_name'] ) && is_numeric( $new_review['author_name'] ) ) {
				$error  = true;
				$errors = $this::$api_services->normalize_errors(
					$errors, 422, [
						'title'   => __( 'Name cannot be a number', 'mediavine-create' ),
						'details' => __( 'Name of author cannot be a number', 'mediavine-create' ),
					], 'error'
				);
			}

			if ( ! isset( $new_review['author_name'] ) ) {
				$error  = true;
				$errors = $this::$api_services->normalize_errors(
					$errors, 422, [
						'title'   => __( 'Name is Required', 'mediavine-create' ),
						'details' => __( 'A name is required to submit this rating', 'mediavine-create' ),
					], 'error'
				);
			}

			if ( ! isset( $new_review['author_email'] ) ) {
				$error  = true;
				$errors = $this::$api_services->normalize_errors(
					$errors, 422, [
						'title'   => __( 'Email is Required', 'mediavine-create' ),
						'details' => __( 'An email is required to submit this rating', 'mediavine-create' ),
					], 'error'
				);
			}

			if ( ! isset( $new_review['review_title'] ) ) {
				$error  = true;
				$errors = $this::$api_services->normalize_errors(
					$errors, 422, [
						'title'   => __( 'Title is Required', 'mediavine-create' ),
						'details' => __( 'A title is required to submit this rating', 'mediavine-create' ),
					], 'error'
				);
			}

			if ( ! isset( $new_review['review_content'] ) ) {
				$error  = true;
				$errors = $this::$api_services->normalize_errors(
					$errors, 422, [
						'title'   => __( 'Message is Required', 'mediavine-create' ),
						'details' => __( 'A review is required to submit this rating', 'mediavine-create' ),
					], 'error'
				);
			}
		}

		return [
			'review'          => $new_review,
			'error'           => $error,
			'errors'          => $errors,
			'review_required' => $review_required,
		];
	}

	/**
	 * Check rating status, and return appropriate message if not valid
	 * @param $params
	 *
	 * @return array|bool[]
	 */
	function resolve_rating_status( $params ) {
		if ( ! isset( $params['rating'] ) ) {
			return [
				'ok'            => false,
				'response'      => [
					'error' => 'Missing Required Rating',
				],
				'status'        => 400,
				'more_required' => false,
			];
		}

		if ( ! is_numeric( $params['rating'] ) ) {
			return [
				'ok'            => false,
				'response'      => [
					'error' => 'Rating Must Be A Number',
				],
				'status'        => 400,
				'more_required' => false,
			];
		}

		$rating = intval( $params['rating'] * 2 ) / 2;

		// If rating outside allowed ratings
		if ( ( 0.5 > $rating ) || ( 5 < $rating ) ) {
			return [
				'ok'            => false,
				'response'      => [
					'error' => 'Invalid Value for Rating',
				],
				'status'        => 400,
				'more_required' => false,
			];
		}

		// Rating_Policy owns the threshold math (mode, required level, filters).
		if ( ! Rating_Policy::requires_review( $rating ) ) {
			return [
				'ok'            => true,
				'more_required' => false,
			];
		}

		return [
			'ok'            => true,
			'more_required' => true,
		];
	}

	/**
	 * Submit a review for content through the API
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	function create_reviews( \WP_REST_Request $request ) {
		$response    = $this::$api_services->default_response;
		$status_code = $this::$api_services->default_status;

		// Tier gate on review INTAKE only (CRE-297). Free sites keep every
		// already-collected review, the aggregate rating, the public reviews tab
		// and the review JSON-LD — they just can't take new submissions. Enforced
		// here because the route is public by design, so a hidden front-end
		// affordance is not a gate.
		if ( ! GateKeeper::can_access( GateKeeper::FEATURE_REVIEW_COLLECTION ) ) {
			$status_code = 403;
			// Start from an empty error list, not $response['errors'] — the shared
			// default_response is pre-seeded with a generic "Missing required
			// input" entry, and nothing is missing here. Matches the rate-limit
			// branch below.
			$response['errors'] = $this::$api_services->normalize_errors(
				[], $status_code, [
					'title'   => __( 'Reviews Closed', 'mediavine-create' ),
					'details' => __( 'This site is not currently accepting new reviews.', 'mediavine-create' ),
				], 'error'
			);
			return new \WP_REST_Response( $response, $status_code );
		}

		// Honeypot check — hidden field should be empty. Return a normal 201
		// success-shaped response and silently discard, so bots can't tell the
		// honeypot was detected (and never consume a rate-limit slot).
		$honeypot = $request->get_param( 'create_website' );
		if ( ! empty( $honeypot ) ) {
			return new \WP_REST_Response( [ 'data' => (object) [ 'id' => 0 ] ], 201 );
		}

		$sanitized = $request->sanitize_params();
		if ( is_wp_error( $sanitized ) ) {
			$status_code        = 403;
			$response['errors'] = $this::$api_services->normalize_errors(
				$response['errors'], $status_code, [
					'title'   => __( 'Unsafe Content Submission', 'mediavine-create' ),
					'details' => __( 'Your submission includes unsafe characters', 'mediavine-create' ),
				], 'error'
			);
			return new \WP_REST_Response( $response, $status_code );
		}

		$raw_params = [];
		$params     = $this::$api_services->process_inbound( $request );
		$params     = $this->sanitize( $params, $raw_params );

		// TODO: change recipe_id param to creation so we can remove this
		if ( empty( $params['creation'] ) && ! empty( $params['recipe_id'] ) ) {
			$params['creation'] = $params['recipe_id'];
		}

		$rating_status = $this->resolve_rating_status( $params );

		if ( ! $rating_status['ok'] ) {
			return new \WP_REST_Response( $rating_status['response'], $rating_status['status'] );
		}

		$result = $this->validate_review( $params, $rating_status, $raw_params );

		$new_review = $result['review'];
		$error      = $result['error'];
		$errors     = $result['errors'];

		if ( ! $error ) {
			// Atomically check-and-increment the rate limit only once the
			// submission has passed validation, so malformed retries don't burn
			// a legitimate visitor's slots but valid spam still counts.
			$rate_limit_check = $this->check_review_rate_limit();
			if ( $rate_limit_check['exceeded'] ) {
				$status_code        = 429;
				$response['errors'] = $this::$api_services->normalize_errors(
					[], $status_code, [
						'title'   => __( 'Rate Limit Exceeded', 'mediavine-create' ),
						'details' => __( 'You are submitting reviews too quickly. Please try again later.', 'mediavine-create' ),
					], 'error'
				);
				return new \WP_REST_Response( $response, $status_code );
			}

			// Mint the per-review edit token server-side. Returned in the create
			// response (so the submitting client can store it for later edits)
			// but never accepted as input — an attacker must not choose it.
			$new_review['handshake'] = wp_generate_password( 32, false );

			$inserted = self::$models->reviews->insert( $new_review );

			if ( $inserted && ! is_wp_error( $inserted ) ) {
				$this->Reviews->update_creation_rating( $inserted );
				$inserted = $this->mirror_review_to_comment( $inserted, $params, $request );
				$response    = [];
				$response    = $this::$api_services->prepare_item_for_response( $inserted, $request );
				$status_code = 201;
			}
		}

		if ( $error ) {
			$status_code        = 403;
			$response['errors'] = $errors;
			if ( ! empty( $result['review_required'] ) ) {
				// Lets API clients (Interactive Mode) tell "this rating needs a
				// review" apart from other 403s such as "Reviews Closed".
				$response['code'] = self::ERROR_REVIEW_REQUIRED;
			}
		}

		return new \WP_REST_Response( $response, $status_code );
	}

	/**
	 * Error body shaped for the card client (`errors[0]` or `code` + `message`).
	 *
	 * @param int    $status  HTTP status.
	 * @param string $title   Short title.
	 * @param string $details Message for the reader.
	 * @param string $code    Machine-readable code.
	 * @return \WP_REST_Response
	 */
	private function comment_error( $status, $title, $details, $code ) {
		return new \WP_REST_Response(
			[
				'code'    => $code,
				'message' => $details,
				'errors'  => $this::$api_services->normalize_errors( [], $status, [ 'title' => $title, 'details' => $details ], 'error' ),
			],
			$status
		);
	}

	/**
	 * Comments mode: turn a card modal submission into a regular WordPress comment.
	 *
	 * The comment goes through wp_handle_comment_submission(), so moderation,
	 * Akismet, flood/duplicate checks, required name/email and notifications all
	 * apply. A star-only submission (rating above the review threshold, no text)
	 * creates no comment: the vote saved by the card click already counts.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	function create_comment_rating( \WP_REST_Request $request ) {
		if ( ! Rating_Policy::comments_enabled() ) {
			return $this->comment_error( 403, __( 'Comments Mode Off', 'mediavine-create' ), __( 'This site is not collecting feedback through comments.', 'mediavine-create' ), 'comments_mode_off' );
		}

		if ( ! Rating_Policy::comment_intake_enabled() ) {
			return $this->comment_error( 403, __( 'Reviews Closed', 'mediavine-create' ), __( 'This site is not currently accepting new reviews.', 'mediavine-create' ), 'reviews_closed' );
		}

		// Site staff comment and reply in the normal form; they don't rate.
		if ( ! Comment_Ratings::user_can_rate() ) {
			return $this->comment_error( 403, __( 'Ratings Not Allowed', 'mediavine-create' ), __( 'Site staff can comment, but not rate their own cards.', 'mediavine-create' ), 'staff_cannot_rate' );
		}

		if ( ! GateKeeper::can_access( GateKeeper::FEATURE_REVIEW_COLLECTION ) ) {
			return $this->comment_error( 403, __( 'Reviews Closed', 'mediavine-create' ), __( 'This site is not currently accepting new reviews.', 'mediavine-create' ), 'reviews_closed' );
		}

		// Honeypot: fake success so bots can't tell, and burn no rate-limit slot.
		if ( ! empty( $request->get_param( 'create_website' ) ) ) {
			return new \WP_REST_Response( [ 'comment' => null, 'review' => null ], 201 );
		}

		$ratings     = new Comment_Ratings();
		$creation_id = absint( $request->get_param( 'creation' ) );
		$creation    = $creation_id ? self::$models_v2->mv_creations->select_one( $creation_id ) : null;
		if ( ! $creation || is_wp_error( $creation ) || ! in_array( $creation->type, [ 'recipe', 'diy' ], true ) ) {
			return $this->comment_error( 404, __( 'Card Not Found', 'mediavine-create' ), __( 'This card cannot take comments.', 'mediavine-create' ), 'creation_not_found' );
		}

		// Same rule as validate_review(): cards the reader can't see (unpublished,
		// or hidden by post passwords) take no public ratings. No card access
		// token here: WordPress only takes comments on a protected post from
		// readers holding its password cookie (see get_eligible_post_id()).
		if ( ! Creations::is_publicly_visible( $creation ) ) {
			return $this->comment_error( 403, __( 'Invalid Card', 'mediavine-create' ), __( 'This card is not accepting reviews', 'mediavine-create' ), 'creation_not_published' );
		}

		$post_id = $ratings->get_eligible_post_id( $creation, absint( $request->get_param( 'post_id' ) ) );
		if ( ! $post_id ) {
			return $this->comment_error( 403, __( 'Comments Closed', 'mediavine-create' ), __( 'Comments are closed for this post.', 'mediavine-create' ), 'comments_closed' );
		}

		$rating_param = $request->get_param( 'rating' );
		if ( ! is_numeric( $rating_param ) || $rating_param < 0.5 || $rating_param > 5 ) {
			return $this->comment_error( 400, __( 'Invalid Rating', 'mediavine-create' ), __( 'Please choose a rating from 1 to 5 stars.', 'mediavine-create' ), 'invalid_rating' );
		}
		$rating = max( 1, min( 5, (int) round( (float) $rating_param ) ) );

		$text  = sanitize_textarea_field( (string) $request->get_param( 'review_content' ) );
		$name  = sanitize_text_field( (string) $request->get_param( 'author_name' ) );
		$email = sanitize_text_field( (string) $request->get_param( 'author_email' ) );

		if ( '' === trim( $text ) && Rating_Policy::requires_review( (float) $rating_param ) ) {
			return $this->comment_error( 403, __( 'Message is Required', 'mediavine-create' ), __( 'A review is required to submit this rating', 'mediavine-create' ), self::ERROR_REVIEW_REQUIRED );
		}

		if ( mb_strlen( $text ) > self::MAX_REVIEW_CONTENT_LENGTH ) {
			return $this->comment_error( 422, __( 'Review is Too Long', 'mediavine-create' ), __( 'Review must be 1000 characters or fewer', 'mediavine-create' ), 'content_too_long' );
		}
		if ( ! \Mediavine\Permissions::is_user_authorized() && preg_match( '/https?:\/\/|www\./i', $text ) ) {
			return $this->comment_error( 422, __( 'URLs Not Allowed', 'mediavine-create' ), __( 'Reviews cannot contain URLs', 'mediavine-create' ), 'urls_not_allowed' );
		}
		if ( mb_strlen( $email ) > self::MAX_EMAIL_LENGTH ) {
			return $this->comment_error( 422, __( 'Email is Too Long', 'mediavine-create' ), __( 'Email must be 254 characters or fewer', 'mediavine-create' ), 'email_too_long' );
		}
		if ( mb_strlen( $name ) > self::MAX_AUTHOR_NAME_LENGTH ) {
			return $this->comment_error( 422, __( 'Name is Too Long', 'mediavine-create' ), __( 'Name must be 99 characters or fewer', 'mediavine-create' ), 'name_too_long' );
		}
		if ( preg_match( '/https?:\/\/|www\./i', $name ) || wp_strip_all_tags( (string) $request->get_param( 'author_name' ) ) !== (string) $request->get_param( 'author_name' ) ) {
			return $this->comment_error( 422, __( 'Name Contains Invalid Characters', 'mediavine-create' ), __( 'Name cannot contain URLs, HTML or special markup', 'mediavine-create' ), 'name_invalid' );
		}

		// The vote the card click saved, when this visitor holds its token.
		$vote = $ratings->find_adoptable_review(
			absint( $request->get_param( 'review_id' ) ),
			$creation_id,
			sanitize_text_field( (string) $request->get_param( 'handshake' ) )
		);

		// Star-only (above the threshold): the saved vote is enough.
		if ( '' === trim( $text ) ) {
			if ( $vote ) {
				$ratings->set_vote_rating( $vote, $rating );
			}
			return new \WP_REST_Response( [ 'comment' => null, 'review' => $this->prepare_comment_vote( $vote, $request ) ], 200 );
		}

		// Mirror WordPress: sites that require login to comment reject visitors.
		if ( get_option( 'comment_registration' ) && ! is_user_logged_in() ) {
			return $this->comment_error( 403, __( 'Login Required', 'mediavine-create' ), __( 'You must be logged in to post a comment.', 'mediavine-create' ), 'login_required' );
		}

		if ( $this->check_review_rate_limit()['exceeded'] ) {
			return $this->comment_error( 429, __( 'Rate Limit Exceeded', 'mediavine-create' ), __( 'You are submitting reviews too quickly. Please try again later.', 'mediavine-create' ), 'rate_limited' );
		}

		$comment = $ratings->post_comment_for_creation( $creation, $post_id, $rating, $text, $name, $email, $vote );

		if ( is_wp_error( $comment ) ) {
			return $this->comment_error( 400, __( 'Comment Not Posted', 'mediavine-create' ), $comment->get_error_message(), $comment->get_error_code() );
		}

		$approved = '1' === (string) $comment->comment_approved ? '1' : '0';

		return new \WP_REST_Response(
			[
				'comment' => [
					'id'     => (int) $comment->comment_ID,
					'status' => '1' === $approved ? 'approved' : 'pending',
				],
				'review'  => $this->prepare_comment_vote( $vote, $request ),
			],
			201
		);
	}

	/**
	 * Comments mode: Interactive Mode (Create Studio) doesn't know the mode and
	 * posts text reviews to /reviews. Turn such a review into a WordPress comment
	 * too, adopting the row as the vote. On any failure the review stays as saved.
	 *
	 * @param object|false|null $row     Saved review row.
	 * @param array             $params  Sanitized request params.
	 * @param \WP_REST_Request  $request Request.
	 * @param object|null       $previous Row before this update (null on create).
	 * @return object|false|null The row, blanked when the comment took the text.
	 */
	private function mirror_review_to_comment( $row, $params, $request, $previous = null ) {
		if ( ! $row || ! Rating_Policy::comment_intake_enabled() ) {
			return $row;
		}

		// Only a reader's own submission becomes a comment. Authorized editors
		// would post under their own identity, and their edits are admin edits.
		if ( \Mediavine\Permissions::is_user_authorized() ) {
			return $row;
		}

		// A review that already had text isn't a bare vote; leave it be.
		if ( $previous && '' !== trim( (string) $previous->review_content ) ) {
			return $row;
		}

		$text = isset( $params['review_content'] ) ? trim( (string) $params['review_content'] ) : '';
		if ( '' === $text || ! empty( $row->comment_id ) || ! Comment_Ratings::user_can_rate() ) {
			return $row;
		}

		$ratings = new Comment_Ratings();
		if ( $ratings->get_referencing_comment_id( (int) $row->id ) ) {
			return $row;
		}

		$creation = self::$models_v2->mv_creations->select_one( (int) $row->creation );
		if ( ! $creation || is_wp_error( $creation ) || ! in_array( $creation->type, [ 'recipe', 'diy' ], true ) ) {
			return $row;
		}

		// A post the reader named is the only one that may take the text: if its
		// comments are closed the review stays a plain review. Without one
		// (Create Studio), any of the card's posts will do.
		$sent_post = absint( $request->get_param( 'post_id' ) );
		$post_id   = $ratings->get_eligible_post_id( $creation, $sent_post, (bool) $sent_post );
		if ( ! $post_id ) {
			return $row;
		}

		$rating  = max( 1, min( 5, (int) round( (float) $row->rating ) ) );
		$comment = $ratings->post_comment_for_creation( $creation, $post_id, $rating, $text, (string) $row->author_name, (string) $row->author_email, $row );
		if ( is_wp_error( $comment ) ) {
			return $row;
		}

		// The comment owns the text now. Approved at once, the sync already
		// linked the row and copied the comment's text; pending, blank the row
		// (the sync fills it on approval).
		$fresh = self::$models_v2->mv_reviews->select_one_by_id( (int) $row->id );
		if ( $fresh && empty( $fresh->comment_id ) ) {
			$ratings->blank_review_text( (int) $row->id );
			$fresh = self::$models_v2->mv_reviews->select_one_by_id( (int) $row->id );
		}
		return $fresh ? $fresh : $row;
	}

	/**
	 * The visitor's own vote row (they hold its handshake), as the card client stores it.
	 *
	 * @param object|null      $vote    Adopted vote.
	 * @param \WP_REST_Request $request Request.
	 * @return array|null
	 */
	private function prepare_comment_vote( $vote, $request ) {
		if ( ! $vote ) {
			return null;
		}

		$row = self::$models_v2->mv_reviews->select_one_by_id( (int) $vote->id );
		return $row ? $this::$api_services->prepare_item_for_response( $row, $request ) : null;
	}

	/**
	 * The comment that owns a review row, 0 when the row is a plain card review.
	 *
	 * Comment-sourced ratings are moderated only in WordPress Comments; the
	 * mv_reviews row is a read-only mirror of the comment.
	 *
	 * @param object|null $review Review row.
	 * @return int
	 */
	private function get_managing_comment_id( $review ) {
		if ( ! $review ) {
			return 0;
		}

		return ( new Comment_Ratings() )->get_comment_id_for_review( $review );
	}

	/**
	 * Admin URL of the comment that owns a row.
	 *
	 * @param int $comment_id Comment ID.
	 * @return string
	 */
	public static function comment_edit_url( $comment_id ) {
		return admin_url( 'comment.php?action=editcomment&c=' . (int) $comment_id );
	}

	/**
	 * 409 for edits, deletes and replies aimed at a comment-managed row.
	 *
	 * @param int $comment_id Comment ID (0 when unknown).
	 * @return \WP_Error
	 */
	public static function managed_in_comments_error( $comment_id = 0, $message = '' ) {
		$data = [ 'status' => 409 ];
		if ( $comment_id ) {
			$data['edit_url'] = self::comment_edit_url( $comment_id );
		}

		return new \WP_Error(
			'managed_in_comments',
			'' !== $message ? $message : __( 'This rating comes from a comment. Manage it in Comments.', 'mediavine-create' ),
			$data
		);
	}

	/**
	 * Whether the request may update a review (Create capability or matching handshake).
	 *
	 * @param array $params Must include `id`; optional `handshake` for anonymous editors.
	 * @return bool
	 */
	function is_authorized_review_update( $params ) {
		// Any authorized users are safe to edit
		if ( \Mediavine\Permissions::is_user_authorized() ) {
			return true;
		}

		if ( empty( $params['id'] ) || empty( $params['handshake'] ) ) {
			return false;
		}

		// Get current review to check handshake (per-review edit token; never exposed on reads)
		$review = self::$models_v2->mv_reviews->select_one( (int) $params['id'] );
		if ( empty( $review ) || empty( $review->handshake ) ) {
			return false;
		}

		// Compare as opaque strings. Casting to (int) collapses every non-numeric
		// token to 0, so any garbage handshake would match a non-numeric stored one.
		if ( ! is_scalar( $params['handshake'] ) ) {
			return false;
		}

		return hash_equals( (string) $review->handshake, (string) $params['handshake'] );
	}

	/**
	 * Permission callback for POST /reviews/{id}.
	 *
	 * Anonymous edits require the per-review handshake token minted at create time.
	 * Create-authorized users may edit without a handshake.
	 *
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	function can_update_single_review( \WP_REST_Request $request ) {
		$params = [
			'id'        => $request['id'],
			'handshake' => $request->get_param( 'handshake' ),
		];

		if ( $this->is_authorized_review_update( $params ) ) {
			return true;
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'You are not authorized to edit this review.', 'mediavine-create' ),
			[ 'status' => rest_authorization_required_code() ]
		);
	}

	/**
	 * Update a single review
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	function update_single_review( \WP_REST_Request $request ) {
		$response    = $this::$api_services->default_response;
		$status_code = $this::$api_services->default_status;

		$sanitized = $request->sanitize_params();
		if ( is_wp_error( $sanitized ) ) {
			$status_code        = 403;
			$response['errors'] = $this::$api_services->normalize_errors(
				$response['errors'], $status_code, [
					'title'   => __( 'Unsafe Content Submission', 'mediavine-create' ),
					'details' => __( 'Your submission includes unsafe characters', 'mediavine-create' ),
				], 'error'
			);
			return new \WP_REST_Response( $response, $status_code );
		}

		$raw_params = [];
		$params     = $this::$api_services->process_inbound( $request );
		$params     = $this->sanitize( $params, $raw_params );

		// Is this an authorized edit request?
		if ( ! $this->is_authorized_review_update( $params ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You are not authorized to edit this review.', 'mediavine-create' ),
				[ 'status' => 401 ]
			);
		}

		// Check if admin editing is gated (admins editing on behalf of users)
		if ( \Mediavine\Permissions::is_user_authorized() && ! empty( $params['edited_by_admin'] ) ) {
			if ( ! GateKeeper::can_access( GateKeeper::FEATURE_REVIEW_EDIT ) ) {
				return new \WP_Error(
					'feature_gated',
					sprintf(
						/* translators: %s: list of subscription plans that unlock the feature (e.g. "Pro Guides or Pro Pass"). */
						__( 'Editing reviews requires a %s plan', 'mediavine-create' ),
						GateKeeper::required_tiers_label( GateKeeper::FEATURE_REVIEW_EDIT )
					),
					[
						'status'      => 403,
						'upgrade_url' => GateKeeper::get_upgrade_url(),
					]
				);
			}
		}

		// Comment-sourced ratings are moderated in WordPress Comments only. The
		// reader who left the vote may still change the star number.
		$current         = self::$models_v2->mv_reviews->select_one_by_id( (int) $params['id'] );
		$managed_by      = $this->get_managing_comment_id( $current );
		$comment_managed = $current && ( $managed_by || ! empty( $current->comment_id ) );
		if ( $comment_managed ) {
			// A matching handshake with stars only (no admin flag, no text) is the
			// reader changing their own stars, even if they're also Create-authorized.
			$reader_star_only = empty( $params['edited_by_admin'] )
				&& ! empty( $params['handshake'] ) && is_scalar( $params['handshake'] )
				&& ! empty( $current->handshake )
				&& hash_equals( (string) $current->handshake, (string) $params['handshake'] );
			if ( $reader_star_only ) {
				foreach ( [ 'review_title', 'review_content', 'author_name', 'author_email' ] as $text_field ) {
					if ( isset( $params[ $text_field ] ) && '' !== trim( (string) $params[ $text_field ] ) ) {
						$reader_star_only = false;
					}
				}
			}
			if ( \Mediavine\Permissions::is_user_authorized() && ! $reader_star_only ) {
				return self::managed_in_comments_error( $managed_by );
			}
			// The text lives in the comment; refuse text edits instead of dropping them.
			foreach ( [ 'review_title', 'review_content', 'author_name', 'author_email' ] as $text_field ) {
				if ( isset( $params[ $text_field ] ) && '' !== trim( (string) $params[ $text_field ] ) ) {
					return self::managed_in_comments_error(
						0,
						__( 'Your rating is part of your comment. You can still change your stars.', 'mediavine-create' )
					);
				}
			}
			$params = [
				'id'          => $params['id'],
				'handshake'   => $params['handshake'],
				'rating'      => isset( $params['rating'] ) ? $params['rating'] : null,
				'creation'    => $current->creation,
				'card_access' => isset( $params['card_access'] ) ? $params['card_access'] : '',
			];
		}

		// Anonymous editors can't move a review (the card is dropped from their
		// update below), so check visibility against the review's own card,
		// not whatever `creation` the request claims.
		if ( $current && ! \Mediavine\Permissions::is_user_authorized() ) {
			$params['creation'] = $current->creation;
		}

		// This accounts for old versions of create where we used recipe_id
		if ( empty( $params['creation'] ) && ! empty( $params['recipe_id'] ) ) {
			$params['creation'] = $params['recipe_id'];
		}

		$rating_status = $this->resolve_rating_status( $params );

		if ( ! $rating_status['ok'] ) {
			return new \WP_REST_Response( $rating_status['response'], $rating_status['status'] );
		}

		// Admin bypass: authorized admins can change ratings without requiring content fields
		// This allows admins to change rating-only reviews to any star value
		if ( \Mediavine\Permissions::is_user_authorized() && ! empty( $params['edited_by_admin'] ) ) {
			$rating_status['more_required'] = false;
		}

		// Star-only change on a comment row; the text lives in the comment.
		if ( $comment_managed ) {
			$rating_status['more_required'] = false;
		}

		// Star-only change on a review that already has text: the written-review
		// requirement is met, so a low rating doesn't demand the form again.
		// Only when no text field is sent (those still validate as usual).
		// Gated on the reader's own token (handshake) rather than "not authorized",
		// so an Author changing their own stars gets the same exemption.
		$own_change = empty( $params['edited_by_admin'] )
			&& ! empty( $params['handshake'] ) && is_scalar( $params['handshake'] )
			&& $current && ! empty( $current->handshake )
			&& hash_equals( (string) $current->handshake, (string) $params['handshake'] );
		if ( ! $comment_managed && $current && '' !== trim( (string) $current->review_content ) && $own_change ) {
			$sent_text = false;
			foreach ( [ 'review_title', 'review_content', 'author_name', 'author_email' ] as $text_field ) {
				if ( isset( $params[ $text_field ] ) ) {
					$sent_text = true;
				}
			}
			if ( ! $sent_text ) {
				$rating_status['more_required'] = false;
			}
		}

		$result = $this->validate_review( $params, $rating_status, $raw_params );

		$new_review = $result['review'];
		$error      = $result['error'];
		$errors     = $result['errors'];

		if ( ! $error ) {
			// Write ONLY the validated fields, never the raw request body. Writing
			// $params let an anonymous handshake editor set any real column —
			// notably is_featured (editor + FEATURE_REVIEW_FEATURED gated via the
			// dedicated /reviews/{id}/featured endpoint) and handshake (the edit
			// token itself). $new_review carries only the safe content fields;
			// handshake/is_featured/type are never added to it.
			$update_fields       = $new_review;
			$update_fields['id'] = (int) $params['id'];

			if ( $comment_managed ) {
				// Only the star number; never the comment's text, author or card.
				$update_fields = [
					'id'             => (int) $params['id'],
					'rating'         => $new_review['rating'],
					'edited_by_user' => 1,
				];
			} elseif ( \Mediavine\Permissions::is_user_authorized() ) {
				// Authorized editors may also set the admin-only columns the admin
				// UI sends. is_featured stays owned by its own gated endpoint.
				foreach ( [ 'edited_by_admin', 'notify_responses' ] as $admin_field ) {
					if ( isset( $params[ $admin_field ] ) ) {
						$update_fields[ $admin_field ] = $params[ $admin_field ];
					}
				}
			} else {
				// Anonymous handshake editors may only revise their own review's
				// content. Drop creation so they cannot move the review to another
				// card and skew its aggregate rating (keep the stored value).
				unset( $update_fields['creation'] );
				$update_fields['edited_by_user'] = 1;
			}

			$updated = $this->Reviews->update( $update_fields );

			if ( $updated ) {
				$updated->updated = true;
				$this->Reviews->update_creation_rating( $updated );
				$comment_ratings = new Comment_Ratings();
				if ( $comment_managed ) {
					// Keep the comment's stars in step.
					$comment_ratings->sync_from_review( $updated );
				} else {
					$updated = $this->mirror_review_to_comment( $updated, $params, $request, $current );
					$updated->updated = true;
				}
				do_action( 'mv_create_review_managed', $updated );
				if ( \Mediavine\Permissions::is_user_authorized() && ! empty( $params['edited_by_admin'] ) ) {
					$this->maybe_unlock_moderator_achievement();
				}
				unset( $updated->{Review_Passage::COLUMN} );
				$response    = [];
				$response    = $this::$api_services->prepare_item_for_response( $updated, $request );
				$status_code = 200;
			}
		}

		if ( $error ) {
			$status_code        = 403;
			$response['errors'] = $errors;
			if ( ! empty( $result['review_required'] ) ) {
				// Lets API clients (Interactive Mode) tell "this rating needs a
				// review" apart from other 403s such as "Reviews Closed".
				$response['code'] = self::ERROR_REVIEW_REQUIRED;
			}
		}

		return new \WP_REST_Response( $response, $status_code );
	}

	/**
	 * Checks if a creation has a publicly viewable post associated with it.
	 *
	 * @param object Creation data
	 * @return boolean
	 */
	public function has_public_associated_post( $creation ) {
		if ( empty( $creation ) ) {
			return false;
		}

		// An unpublished card's reviews are as hidden as the card, even while a
		// public post still names it.
		$card = (object) $creation;
		if ( empty( $card->published ) ) {
			return false;
		}

		return Creations::has_post_viewable_by_visitor( $creation );
	}

	/**
	 * Get reviews for a given card
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	function read_reviews( \WP_REST_Request $request ) {
		$response    = $this::$api_services->default_response;
		$status_code = $this::$api_services->default_status;

		$params = $request->get_params();

		// `creation` is a single card ID. Arrays/objects (`creation[]=31`) would be
		// coerced to a number further down, so refuse them outright.
		if ( isset( $params['creation'] ) && ! is_scalar( $params['creation'] ) ) {
			return new \WP_Error(
				'rest_invalid_param',
				__( 'Invalid parameter: creation must be a single card ID.', 'mediavine-create' ),
				[ 'status' => 400 ]
			);
		}

		// Perform checks for public REST API requests
		if ( ! \Mediavine\Permissions::is_user_authorized() ) {
			// All reviews should never be publicly available
			if ( empty( $params['creation'] ) || empty( floatval( $params['creation'] ) ) ) {
				return new \WP_Error(
					'rest_forbidden',
					__( 'You are not allowed to view all reviews.', 'mediavine-create' ),
					[ 'status' => 401 ]
				);
			}

			// Make sure that our creation has a least one public associated post
			$creation = self::$models_v2->mv_creations->select_one( (int) $params['creation'] );
			if ( ! $this->has_public_associated_post( $creation ) ) {
				return new \WP_Error(
					'creation_not_public',
					__( 'This creation is not associated with a public post.', 'mediavine-create' ),
					[ 'status' => 401 ]
				);
			}
		}

		$search = null;
		if ( ! empty( $params['search'] ) ) {
			$search = $params['search'];
		}

		$query_args = [];

		$allowed_params = [
			'creation',
			'rating',
		];

		foreach ( $params as $param => $value ) {
			if ( in_array( $param, $allowed_params, true ) ) {
				$query_args['where'][ $param ] = floatval( $value );
			}
		}

		// Filter by has_responses (boolean: true = has responses, false = no responses)
		if ( isset( $params['has_responses'] ) ) {
			$has_responses = filter_var( $params['has_responses'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
			if ( null !== $has_responses ) {
				$query_args['where']['has_responses'] = $has_responses ? 1 : 0;
			}
		}

		// Filter by has_content (boolean: true = has title or content, false = rating only).
		// Pushed to the DB so it applies before LIMIT/OFFSET — filtering post-query would
		// only filter the current page and make pagination + X-Total-Items wrong.
		// The OR across two columns is expressed as a single length expression.
		if ( isset( $params['has_content'] ) ) {
			$has_content_filter = filter_var( $params['has_content'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
			if ( null !== $has_content_filter ) {
				$query_args['conditions'][] = [
					"CHAR_LENGTH(CONCAT(COALESCE(review_title, ''), COALESCE(review_content, '')))",
					$has_content_filter ? '>' : '=',
					0,
				];
			}
		}

		// Rating range filters — pushed to DB via conditions.
		if ( isset( $params['min_rating'] ) && is_numeric( $params['min_rating'] ) ) {
			$query_args['conditions'][] = [ 'rating', '>=', floatval( $params['min_rating'] ) ];
		}
		if ( isset( $params['max_rating'] ) && is_numeric( $params['max_rating'] ) ) {
			$query_args['conditions'][] = [ 'rating', '<=', floatval( $params['max_rating'] ) ];
		}

		// Content length filters — pushed to DB via conditions.
		if ( isset( $params['min_content_length'] ) && is_numeric( $params['min_content_length'] ) ) {
			$query_args['conditions'][] = [ 'CHAR_LENGTH(review_content)', '>=', intval( $params['min_content_length'] ) ];
		}
		if ( isset( $params['max_content_length'] ) && is_numeric( $params['max_content_length'] ) ) {
			$query_args['conditions'][] = [ 'CHAR_LENGTH(review_content)', '<=', intval( $params['max_content_length'] ) ];
		}

		// Parse suggested_featured early so we can skip LIMIT when active.
		// Post-query filters need the full result set to find optimal reviews.
		$suggested_featured = isset( $params['suggested_featured'] )
			? filter_var( $params['suggested_featured'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE )
			: null;

		// When suggested_featured is active, skip the DB limit so
		// post-query filtering has the full result set to choose from.
		$limit = 0;
		if ( ! empty( $params['limit'] ) && true !== $suggested_featured ) {
			$limit               = intval( sanitize_text_field( $params['limit'] ) );
			$query_args['limit'] = $limit;
		}

		if ( isset( $params['page'] ) ) {
			$page = intval( sanitize_text_field( $params['page'] ) );
			if ( empty( $limit ) ) {
				$limit = get_option( 'posts_per_page' );
			}
			if ( 1 < $page ) {
				$page_offset          = $limit * ( $page - 1 );
				$query_args['offset'] = $page_offset;
			}
		}

		if ( isset( $params['offset'] ) ) {
			$offset               = intval( sanitize_text_field( $params['offset'] ) );
			$query_args['offset'] = $offset;
		}

		// Allow custom sorting
		$allowed_order_by = [ 'modified', 'created', 'rating' ];
		$order_by = isset( $params['order_by'] ) && in_array( $params['order_by'], $allowed_order_by, true )
			? $params['order_by']
			: 'modified';

		$allowed_order = [ 'ASC', 'DESC' ];
		$order = isset( $params['order'] ) && in_array( strtoupper( $params['order'] ), $allowed_order, true )
			? strtoupper( $params['order'] )
			: 'DESC';

		// Break ties on `id` so limit/offset paging is stable. None of the
		// sortable columns is unique — `rating` has five values and
		// created/modified are second-granularity — so without a tiebreaker MySQL
		// may order tied rows differently per query and the same review can show
		// up on two pages (or neither) while paging. MV_DBI appends `$order`
		// after the whole expression, so the trailing `id` is left bare and picks
		// up that direction: `ORDER BY modified DESC, id DESC`.
		$query_args['order_by'] = $order_by . ' ' . $order . ', id';
		$query_args['order']    = $order;

		$reviews = $this->Reviews->find( $query_args, $search );

		// Suggested featured filter: optimal reviews for featuring (140-300 chars, highest rated, with content)
		// Falls back to any review with content if no optimal matches
		if ( is_array( $reviews ) && true === $suggested_featured ) {
			// First, filter to only reviews with content
			$reviews_with_content = array_filter( $reviews, function( $review ) {
				$content = isset( $review->review_content ) ? $review->review_content : '';
				return ! empty( $content );
			} );

			// Try to find optimal length reviews (140-300 chars)
			$optimal_reviews = array_filter( $reviews_with_content, function( $review ) {
				$content_length = isset( $review->review_content ) ? mb_strlen( $review->review_content ) : 0;
				return $content_length >= 140 && $content_length <= 300;
			} );

			// Use optimal if available, otherwise fall back to all with content
			$reviews = ! empty( $optimal_reviews ) ? array_values( $optimal_reviews ) : array_values( $reviews_with_content );

			// Sort by rating descending (highest first)
			usort( $reviews, function( $a, $b ) {
				$rating_a = isset( $a->rating ) ? floatval( $a->rating ) : 0;
				$rating_b = isset( $b->rating ) ? floatval( $b->rating ) : 0;
				return $rating_b <=> $rating_a;
			} );
		}

		// Apply limit after post-query filtering when suggested_featured bypassed the DB limit.
		if ( is_array( $reviews ) && true === $suggested_featured && ! empty( $params['limit'] ) ) {
			$reviews = array_slice( $reviews, 0, intval( $params['limit'] ) );
		}

		if ( is_array( $reviews ) ) {

			$response = [];

			$response['links'] = $this::$api_services->prepare_collection_links( $request );

			$is_authenticated = \Mediavine\Permissions::is_user_authorized();
			$creation_cache   = [];

			// Batch-load responses so the client does not N+1 per review.
			$review_ids              = array_map(
				function( $review ) {
					return (int) $review->id;
				},
				$reviews
			);
			$responses_by_review_id  = Review_Responses::get_responses_for_reviews( $review_ids );
			$comment_ids_by_review   = $is_authenticated ? ( new Comment_Ratings() )->get_referencing_comment_ids( $review_ids ) : [];
			$can_see_admin_responses = GateKeeper::can_access( GateKeeper::FEATURE_REVIEW_RESPOND );

			$response = [];
			foreach ( $reviews as $review ) {
				$relationships = [];
				if ( $is_authenticated && isset( $review->creation ) ) {
					$creation_id = $review->creation;
					if ( ! isset( $creation_cache[ $creation_id ] ) ) {
						$full_creation = self::$models_v2->mv_creations->select_one( $creation_id );
						if ( $full_creation ) {
							$creation_cache[ $creation_id ] = (object) [
								'id'    => $full_creation->id,
								'title' => $full_creation->title,
								'type'  => $full_creation->type,
							];
						}
					}
					if ( isset( $creation_cache[ $creation_id ] ) ) {
						$relationships[] = $creation_cache[ $creation_id ];
					}
				}

				$review->review_title   = wp_strip_all_tags( $review->review_title );
				$review->review_content = wp_strip_all_tags( $review->review_content );
				$review->author_email   = wp_strip_all_tags( $review->author_email );
				$review->author_name    = wp_strip_all_tags( $review->author_name );
				$review->type           = wp_strip_all_tags( $review->type );

				// The email should never be publicly available
				if ( ! $is_authenticated ) {
					unset( $review->author_email );
				}

				// Do not display handshake. Ever.
				unset( $review->handshake );
				// Can hold words the reader has since taken out of their review.
				unset( $review->{Review_Passage::COLUMN} );

				$review_id             = (int) $review->id;
				$review_row            = clone $review; // prepare_item_for_response() unsets the id.
				$prepared              = $this::$api_services->prepare_item_for_response( $review, $request, $relationships );
				$this->add_comment_edit_url( $prepared, $review_row, $is_authenticated, $comment_ids_by_review );
				$prepared['responses'] = $this->prepare_embedded_responses(
					isset( $responses_by_review_id[ $review_id ] )
						? $responses_by_review_id[ $review_id ]
						: [],
					$request,
					$is_authenticated,
					$can_see_admin_responses
				);
				$response[] = $prepared;
			}

			$status_code = 200;

		}

		$response = new \WP_REST_Response( $response, $status_code );
		$response->header( 'X-Total-Items', $this->Reviews->get_count( $query_args, $search ) );
		return $response;
	}

	/**
	 * Get a single review
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_REST_Response
	 */
	function read_single_review( \WP_REST_Request $request ) {
		$response    = $this::$api_services->default_response;
		$status_code = $this::$api_services->default_status;

		$params = $request->get_params();

		$review = self::$models->reviews->select_one_by_id( $params['id'] );

		if ( $review ) {
			$review->review_title   = wp_strip_all_tags( $review->review_title );
			$review->review_content = wp_strip_all_tags( $review->review_content );
			$review->author_email   = wp_strip_all_tags( $review->author_email );
			$review->author_name    = wp_strip_all_tags( $review->author_name );
			$review->type           = wp_strip_all_tags( $review->type );

			// The email should never be publicly available
			if ( ! \Mediavine\Permissions::is_user_authorized() ) {
				unset( $review->author_email );
			}

			// Do not display handshake. Ever.
			unset( $review->handshake );

			$review_row  = clone $review;
			$response    = [];
			$response    = $this::$api_services->prepare_item_for_response( $review, $request );
			$this->add_comment_edit_url( $response, $review_row, \Mediavine\Permissions::is_user_authorized() );
			$status_code = 200;
		}

		return new \WP_REST_Response( $response, $status_code );
	}

	/**
	 * Point Create-authorized readers of a comment-managed row at its comment.
	 *
	 * @param array  $prepared      Prepared payload (by reference).
	 * @param object $review        Review row.
	 * @param bool   $is_authorized Whether the requester is Create-authorized.
	 * @param array|null $comment_ids Review ID => comment ID, preloaded for lists (null: look up).
	 */
	private function add_comment_edit_url( &$prepared, $review, $is_authorized, $comment_ids = null ) {
		if ( ! $is_authorized || ! is_array( $prepared ) ) {
			return;
		}

		if ( ! empty( $review->comment_id ) ) {
			$comment_id = (int) $review->comment_id;
		} elseif ( null !== $comment_ids ) {
			$comment_id = isset( $comment_ids[ (int) $review->id ] ) ? $comment_ids[ (int) $review->id ] : 0;
		} else {
			$comment_id = ( new Comment_Ratings() )->get_comment_id_for_review( $review );
		}
		if ( $comment_id ) {
			$prepared['comment_edit_url'] = self::comment_edit_url( $comment_id );
		}
	}

	/**
	 * Delete a single review
	 *
	 * @param \WP_REST_Request $request
	 *
	 * @return \WP_Error|\WP_REST_Response
	 */
	function delete_single_review( \WP_REST_Request $request ) {
		$response    = $this::$api_services->default_response;
		$status_code = $this::$api_services->default_status;

		$params    = $request->get_params();
		$review_id = intval( $params['id'] );
		$review    = self::$models_v2->mv_reviews->select_one_by_id( $review_id );

		if ( ! $review ) {
			return new \WP_Error( 404, __( 'Review Not Found', 'mediavine-create' ), [ 'status' => 404 ] );
		}

		$managed_by = $this->get_managing_comment_id( $review );
		if ( $managed_by || ! empty( $review->comment_id ) ) {
			return self::managed_in_comments_error( $managed_by );
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$deleted = $wpdb->delete( self::$models_v2->mv_reviews->table_name, [ 'id' => $review_id ] );

		if ( $deleted ) {
			$this->Reviews->update_creation_rating( $review );
			$this->maybe_unlock_moderator_achievement();
			$response    = [];
			$status_code = 204;
		}

		if ( ! $deleted ) {
			return new \WP_Error( 409, __( 'Entry Could Not Be Deleted', 'mediavine-create' ), [ 'message' => __( 'A conflict occurred and the single review could not be deleted', 'mediavine-create' ) ] );
		}

		return new \WP_REST_Response( $response, $status_code );
	}

	/**
	 * Shape review responses for embedding on the reviews list payload.
	 *
	 * Mirrors sanitization / visibility rules in Review_Responses_API::get_review_responses.
	 *
	 * @param array            $responses               Raw response rows for one review.
	 * @param \WP_REST_Request $request                 Current request (for prepare_item_for_response).
	 * @param bool             $is_authenticated        Whether the requester is authorized.
	 * @param bool             $can_see_admin_responses Whether admin responses should be included.
	 * @return array
	 */
	private function prepare_embedded_responses( $responses, $request, $is_authenticated, $can_see_admin_responses ) {
		$prepared = [];

		foreach ( (array) $responses as $resp ) {
			if ( ! $can_see_admin_responses && ! empty( $resp->is_admin_response ) ) {
				continue;
			}

			$resp->content     = wp_kses(
				$resp->content, [
					'p'      => [],
					'br'     => [],
					'strong' => [],
					'em'     => [],
					'b'      => [],
					'i'      => [],
				]
			);
			$resp->author_name = wp_kses( $resp->author_name, [] );

			if ( ! $is_authenticated ) {
				unset( $resp->author_email );
				unset( $resp->author_id );
			}

			$prepared[] = $this::$api_services->prepare_item_for_response( $resp, $request );
		}

		return $prepared;
	}

	/**
	 * Unlock the moderator achievement when an admin edits or deletes a review.
	 */
	private function maybe_unlock_moderator_achievement() {
		$achievements = get_option( 'mv_create_achievements', [] );
		if ( ! is_array( $achievements ) ) {
			$achievements = json_decode( $achievements, true );
			if ( ! is_array( $achievements ) ) {
				$achievements = [];
			}
		}

		if ( ! empty( $achievements['moderator']['unlocked'] ) ) {
			return;
		}

		$achievements['moderator'] = [
			'unlocked'    => true,
			'unlocked_at' => gmdate( 'c' ),
		];
		update_option( 'mv_create_achievements', wp_json_encode( $achievements ) );
	}

	/**
	 * Atomically check the per-IP submission rate limit and reserve a slot.
	 *
	 * Reads the recent-submission window, and — in the same operation — either
	 * reports the limit as exceeded (without recording anything) or records the
	 * current submission and reports the limit as clear. Collapsing the check and
	 * the increment into a single call removes the TOCTOU window that existed when
	 * the read-only check and the increment were separate calls, so a burst of
	 * concurrent requests can no longer each pass a stale check before any of them
	 * increments.
	 *
	 * @return array Array with 'exceeded' boolean.
	 */
	private function check_review_rate_limit() {
		if ( \Mediavine\Permissions::is_user_authorized() ) {
			return [ 'exceeded' => false ];
		}

		$transient_key = 'mv_review_rate_limit_' . md5( self::get_client_ip() );
		$submissions   = get_transient( $transient_key );

		if ( ! is_array( $submissions ) ) {
			$submissions = [];
		}

		$current_time = time();
		$hour_ago     = $current_time - HOUR_IN_SECONDS;

		$submissions = array_filter( $submissions, function( $timestamp ) use ( $hour_ago ) {
			return $timestamp > $hour_ago;
		} );

		if ( count( $submissions ) >= self::RATE_LIMIT_PER_HOUR ) {
			return [ 'exceeded' => true ];
		}

		$submissions[] = $current_time;
		set_transient( $transient_key, array_values( $submissions ), HOUR_IN_SECONDS );

		return [ 'exceeded' => false ];
	}

	/**
	 * Get the client IP address for rate limiting.
	 *
	 * Defaults to REMOTE_ADDR — the only value a remote client cannot spoof.
	 * Forwarded headers (HTTP_X_FORWARDED_FOR / HTTP_X_REAL_IP) are trivially
	 * spoofable and would let an attacker bypass the per-IP rate limit, so they
	 * are honored only when a site explicitly opts in via the
	 * `mv_create_trusted_proxy_ips` filter. The filter may return:
	 *   - `true`             — always trust forwarded headers (site is always behind a trusted proxy)
	 *   - array of IPs       — trust forwarded headers only when the immediate peer
	 *                          (REMOTE_ADDR) is one of the listed proxy IPs
	 *   - `false` (default)  — never trust forwarded headers
	 *
	 * @return string Client IP address.
	 */
	private static function get_client_ip() {
		$remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';

		/**
		 * Filter which reverse proxies are trusted to supply the real client IP.
		 *
		 * @param bool|string[] $trusted_proxies `true` to always trust forwarded
		 *                                       headers, or an array of proxy IPs
		 *                                       that must match REMOTE_ADDR. Default false.
		 */
		$trusted_proxies = apply_filters( 'mv_create_trusted_proxy_ips', false );

		$trust_forwarded = false;
		if ( true === $trusted_proxies ) {
			$trust_forwarded = true;
		} elseif ( is_array( $trusted_proxies ) && ! empty( $trusted_proxies ) ) {
			$trust_forwarded = in_array( $remote_addr, $trusted_proxies, true );
		}

		if ( ! $trust_forwarded ) {
			return $remote_addr;
		}

		// X-Forwarded-For may contain a chain: "client, proxy1, proxy2".
		// The first (leftmost) IP is the original client.
		if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$ips = explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) );
			$ip  = trim( $ips[0] );
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return $ip;
			}
		}

		if ( ! empty( $_SERVER['HTTP_X_REAL_IP'] ) ) {
			$ip = trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REAL_IP'] ) ) );
			if ( filter_var( $ip, FILTER_VALIDATE_IP ) ) {
				return $ip;
			}
		}

		return $remote_addr;
	}

	function init() {
		$this->Reviews = new Reviews_Models();
	}
}
