<?php
/**
 * An error answered by (or on the way to) the LLM Pulse API.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Carries the stable error code; the UI maps it to translated copy.
 */
class ApiError extends \Exception {

	/**
	 * Machine code, e.g. ERR_PLAN_REQUIRED.
	 *
	 * @var string
	 */
	public $error_code;

	/**
	 * HTTP status (0 for transport failures).
	 *
	 * @var int
	 */
	public $status;

	/**
	 * Seconds to wait before retrying, when known.
	 *
	 * @var int|null
	 */
	public $retry_after;

	/**
	 * Request id for support.
	 *
	 * @var string
	 */
	public $request_id;

	/**
	 * The error's meta object (connect_url, reason, result_version...).
	 *
	 * @var array
	 */
	public $meta;

	/**
	 * Constructor.
	 *
	 * @param string   $code        Error code.
	 * @param int      $status      HTTP status.
	 * @param string   $message     API message (logged, never shown raw).
	 * @param int|null $retry_after Retry-After seconds.
	 * @param string   $request_id  Request id.
	 * @param array    $meta        Meta.
	 */
	public function __construct( $code, $status = 0, $message = '', $retry_after = null, $request_id = '', array $meta = array() ) {
		parent::__construct( $message ? $message : $code );
		$this->error_code  = (string) $code;
		$this->status      = (int) $status;
		$this->retry_after = null === $retry_after ? null : (int) $retry_after;
		$this->request_id  = (string) $request_id;
		$this->meta        = $meta;
	}

	/**
	 * The page where the user connects or reconnects the source, when the API gives one.
	 *
	 * @return string
	 */
	public function connect_url() {
		return isset( $this->meta['connect_url'] ) && is_string( $this->meta['connect_url'] ) ? $this->meta['connect_url'] : '';
	}

	/**
	 * Whether the error means a data source is not connected.
	 *
	 * @return bool
	 */
	public function is_not_connected() {
		return (bool) preg_match( '/_NOT_CONNECTED$|_ACCESS_REVOKED$/', $this->error_code );
	}

	/**
	 * Whether a new key or a reconnect is the fix.
	 *
	 * @return bool
	 */
	public function needs_reconnect() {
		return in_array( $this->error_code, array( 'ERR_MISSING_AUTH', 'ERR_INVALID_API_KEY', 'ERR_REVOKED_API_KEY', 'ERR_KEY_UNREADABLE', 'ERR_PROJECT_NOT_FOUND', 'ERR_OAUTH_EXPIRED' ), true );
	}
}
