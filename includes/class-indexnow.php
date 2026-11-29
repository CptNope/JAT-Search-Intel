<?php
namespace JAT_Search_Intel;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * IndexNow Integration — ping search engines on publish/update.
 *
 * @since 2.0.0
 */
class IndexNow {

	/**
	 * IndexNow API endpoints by provider.
	 *
	 * @var array<string,string>
	 */
	public const ENDPOINTS = [
		'bing'   => 'https://www.bing.com/indexnow',
		'yandex' => 'https://yandex.com/indexnow',
		'naver'  => 'https://searchadvisor.naver.com/indexnow',
	];

	/**
	 * Option key for the ping log.
	 */
	private const LOG_OPTION = 'jat_search_intel_indexnow_log';

	/**
	 * Max log entries to keep.
	 */
	private const MAX_LOG_ENTRIES = 100;

	/**
	 * Cron hook that submits queued URLs in the background.
	 */
	public const CRON_HOOK = 'jat_search_intel_indexnow_submit';

	/**
	 * Seconds during which the same URL is not submitted again.
	 */
	private const RESUBMIT_GAP = 600;

	/** @var string[] URLs queued during this request. */
	private $queue = [];

	/** @var array */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param array $settings Plugin settings.
	 */
	public function __construct( array $settings ) {
		$this->settings = $settings;

		// IndexNow engines share what one of them receives, so one endpoint is
		// enough. Sites that still carry the old three-engine default send to
		// Bing only; a list someone chose on purpose is left alone.
		if ( isset( $this->settings['indexnow_providers'] ) && [ 'bing', 'yandex', 'naver' ] === array_values( (array) $this->settings['indexnow_providers'] ) ) {
			$this->settings['indexnow_providers'] = [ 'bing' ];
		}

		if ( ! empty( $settings['enable_indexnow'] ) && ! empty( $settings['indexnow_api_key'] ) ) {
			add_action( 'transition_post_status', [ $this, 'on_status_change' ], 10, 3 );
			add_action( 'post_updated', [ $this, 'ping_on_update' ], 10, 3 );
			add_action( self::CRON_HOOK, [ $this, 'submit_queued' ] );
		}

		// Serve the API key verification file.
		add_action( 'init', [ $this, 'serve_key_file' ] );
	}

	/**
	 * Generate a new IndexNow key (8–128 hex characters per the protocol).
	 *
	 * @return string
	 */
	public static function generate_key(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Whether a post should be submitted (public, enabled type, not noindex).
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private function is_submittable( $post ): bool {
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return false;
		}
		$types = (array) ( $this->settings['enabled_post_types'] ?? [ 'post', 'page' ] );
		return in_array( $post->post_type, $types, true ) && ! get_post_meta( $post->ID, '_jat_search_intel_noindex', true );
	}

	/**
	 * Submit on first publish (any enabled post type).
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 */
	public function on_status_change( $new_status, $old_status, $post ): void {
		if ( 'publish' === $new_status && 'publish' !== $old_status && $this->is_submittable( $post ) ) {
			$this->ping_on_publish( (int) $post->ID );
		}
	}

	/**
	 * Ping IndexNow when a post is published.
	 *
	 * @param int $post_id Post ID.
	 */
	public function ping_on_publish( int $post_id ): void {
		if ( wp_is_post_revision( $post_id ) || defined( 'DOING_AUTOSAVE' ) ) {
			return;
		}

		$url = get_permalink( $post_id );
		if ( $url ) {
			$this->queue_url( $url );
		}
	}

	/**
	 * Ping IndexNow when a published post is updated.
	 *
	 * @param int      $post_id     Post ID.
	 * @param \WP_Post $post_after  Post after update.
	 * @param \WP_Post $post_before Post before update.
	 */
	public function ping_on_update( int $post_id, $post_after, $post_before ): void {
		if ( wp_is_post_revision( $post_id ) || defined( 'DOING_AUTOSAVE' ) ) {
			return;
		}

		// Only ping if the post was already published (not a new publish).
		if ( 'publish' !== $post_before->post_status || ! $this->is_submittable( $post_after ) ) {
			return;
		}

		$url = get_permalink( $post_id );
		if ( $url ) {
			$this->queue_url( $url );
		}
	}

	/**
	 * Submit a URL to all enabled IndexNow providers.
	 *
	 * @param string $url The URL to submit.
	 * @return array
	 */
	public function submit_url( string $url ): array {
		$api_key = $this->settings['indexnow_api_key'] ?? '';
		if ( empty( $api_key ) ) {
			return [];
		}

		$providers = $this->settings['indexnow_providers'] ?? array_keys( self::ENDPOINTS );
		$results   = [];

		foreach ( $providers as $provider ) {
			$endpoint = self::ENDPOINTS[ $provider ] ?? null;
			if ( ! $endpoint ) {
				continue;
			}

			$request_url = add_query_arg( [
				'url' => $url,
				'key' => $api_key,
			], $endpoint );

			$response = wp_remote_get( $request_url, [
				'timeout'  => 5,
				'blocking' => true,
			] );

			$status  = wp_remote_retrieve_response_code( $response );
			$success = $status >= 200 && $status < 300;

			$results[ $provider ] = [
				'success' => $success,
				'status'  => $status,
				'message' => $success ? 'OK' : wp_remote_retrieve_response_message( $response ),
			];
		}

		$this->add_log_entry( $url, $results );

		return $results;
	}

	/**
	 * Queue a URL for submission at the end of the request.
	 *
	 * Saving in the block editor fires several save hooks (the post, then the
	 * meta boxes), so URLs are collected and sent once, in the background, and
	 * a URL sent in the last ten minutes is skipped.
	 *
	 * @param string $url URL.
	 */
	public function queue_url( string $url ): void {
		if ( ! $this->queue ) {
			add_action( 'shutdown', [ $this, 'schedule_queue' ] );
		}
		$this->queue[ $url ] = $url;
	}

	/**
	 * Hand the queued URLs to WP-Cron so the editor never waits on IndexNow.
	 */
	public function schedule_queue(): void {
		$urls = [];
		foreach ( $this->queue as $url ) {
			$key = 'jat_si_indexnow_' . md5( $url );
			if ( get_transient( $key ) ) {
				continue;
			}
			set_transient( $key, 1, self::RESUBMIT_GAP );
			$urls[] = $url;
		}
		$this->queue = [];
		if ( $urls ) {
			wp_schedule_single_event( time(), self::CRON_HOOK, [ $urls ] );
		}
	}

	/**
	 * Submit URLs queued by schedule_queue() (runs in WP-Cron).
	 *
	 * @param array $urls URLs.
	 */
	public function submit_queued( $urls ): void {
		foreach ( array_unique( array_map( 'strval', (array) $urls ) ) as $url ) {
			if ( '' !== $url ) {
				$this->submit_url( $url );
			}
		}
	}

	/**
	 * Serve the IndexNow API key verification file.
	 */
	public function serve_key_file(): void {
		$api_key = $this->settings['indexnow_api_key'] ?? '';
		if ( empty( $api_key ) ) {
			return;
		}

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$expected    = '/' . $api_key . '.txt';

		if ( $request_uri === $expected ) {
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo esc_html( $api_key );
			exit;
		}
	}

	/**
	 * Get the ping log.
	 *
	 * @return array
	 */
	public function get_log(): array {
		return get_option( self::LOG_OPTION, [] );
	}

	/**
	 * Clear the ping log.
	 */
	public function clear_log(): void {
		delete_option( self::LOG_OPTION );
	}

	/**
	 * Add an entry to the ping log.
	 *
	 * @param string $url     The URL that was pinged.
	 * @param array  $results Results per provider.
	 */
	private function add_log_entry( string $url, array $results ): void {
		$log = $this->get_log();

		array_unshift( $log, [
			'url'       => $url,
			'results'   => $results,
			'timestamp' => current_time( 'mysql' ),
		] );

		// Trim to max entries.
		$log = array_slice( $log, 0, self::MAX_LOG_ENTRIES );

		update_option( self::LOG_OPTION, $log, false );
	}
}
