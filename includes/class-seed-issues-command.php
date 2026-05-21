<?php
/**
 * WP-CLI command: seed synthetic accessibility issues for local/staging testing.
 *
 * @package AccessibilityCheckerSeedIssues
 */

declare( strict_types=1 );

namespace EqualizeDigital\AccessibilityCheckerSeedIssues\SeedIssues;

use EqualizeDigital\AccessibilityChecker\WPCLI\Command\CLICommandInterface;
use WP_CLI\ExitException;

if ( ! interface_exists( CLICommandInterface::class ) ) {
	return;
}

/**
 * Seeds the accessibility_checker table with synthetic issue rows.
 *
 * ## EXAMPLES
 *
 *     # Seed 100 mixed-state issues
 *     wp accessibility-checker issues seed
 *
 *     # Seed 500 open issues
 *     wp accessibility-checker issues seed --count=500 --mode=open
 *
 *     # Seed against specific posts, specific rules
 *     wp accessibility-checker issues seed --post-ids=1,2,3 --rule-slugs=missing_alt_text,empty_link
 */
class Command implements CLICommandInterface {

	private const SUPPORTED_MODES = [ 'mixed', 'open', 'dismissed', 'global' ];

	/**
	 * WP-CLI proxy (injectable for testing).
	 *
	 * @var class-string|\WP_CLI
	 */
	private $wp_cli;

	/**
	 * Whether --debug was passed.
	 *
	 * @var bool
	 */
	private bool $debug = false;

	/**
	 * @param class-string|\WP_CLI|null $wp_cli Optional WP_CLI proxy for tests.
	 */
	public function __construct( $wp_cli = null ) {
		$this->wp_cli = $wp_cli ?? \WP_CLI::class;
		$this->maybe_enable_debug();
	}

	// ─── CLICommandInterface ──────────────────────────────────────────────────

	/**
	 * Get the full command name registered with WP-CLI.
	 *
	 * @return string
	 */
	public static function get_name(): string {
		return 'accessibility-checker issues seed';
	}

	/**
	 * Get the short (edac) alias.
	 *
	 * @return string
	 */
	public static function get_shortname(): string {
		return 'edac issues seed';
	}

	/**
	 * Return the WP-CLI synopsis descriptor.
	 *
	 * @return array<string,mixed>
	 */
	public static function get_args(): array {
		return [
			'synopsis' => [
				[
					'type'        => 'assoc',
					'name'        => 'count',
					'description' => __( 'How many issue rows to create. Default: 100.', 'accessibility-checker-seed-issues' ),
					'optional'    => true,
					'repeating'   => false,
				],
				[
					'type'        => 'assoc',
					'name'        => 'mode',
					'description' => __( 'Ignore state to seed: mixed (default), open, dismissed, or global.', 'accessibility-checker-seed-issues' ),
					'optional'    => true,
					'repeating'   => false,
				],
				[
					'type'        => 'assoc',
					'name'        => 'post-ids',
					'description' => __( 'Comma-separated post IDs to seed against. Defaults to all published posts.', 'accessibility-checker-seed-issues' ),
					'optional'    => true,
					'repeating'   => false,
				],
				[
					'type'        => 'assoc',
					'name'        => 'rule-slugs',
					'description' => __( 'Comma-separated rule slugs to seed. Defaults to all error/warning rules.', 'accessibility-checker-seed-issues' ),
					'optional'    => true,
					'repeating'   => false,
				],
			],
		];
	}

	// ─── Entry point ─────────────────────────────────────────────────────────

	/**
	 * Run the seeder.
	 *
	 * @param array $options   Positional arguments (unused).
	 * @param array $arguments Associative arguments.
	 * @return void
	 * @throws ExitException On WP-CLI error.
	 */
	public function __invoke( array $options = [], array $arguments = [] ): void {
		global $wpdb;

		// ── Runtime dependency checks ────────────────────────────────────────

		$this->abort_if( ! function_exists( 'edac_register_rules' ),
			__( 'edac_register_rules() is not available. Is Accessibility Checker (free) active?', 'accessibility-checker-seed-issues' )
		);

		$table_name = $wpdb->prefix . 'accessibility_checker';

		$this->abort_if(
			! function_exists( 'edac_get_valid_table_name' ) || ! edac_get_valid_table_name( $table_name ),
			sprintf(
				/* translators: %s: table name */
				__( 'The accessibility_checker table (%s) is missing or invalid. Run the Accessibility Checker setup or scan at least one post first.', 'accessibility-checker-seed-issues' ),
				$table_name
			)
		);

		// ── Parse arguments ──────────────────────────────────────────────────

		$count = max( 1, absint( $arguments['count'] ?? 100 ) );
		$mode  = strtolower( sanitize_text_field( $arguments['mode'] ?? 'mixed' ) );

		if ( ! in_array( $mode, self::SUPPORTED_MODES, true ) ) {
			( $this->wp_cli )::warning(
				sprintf(
					/* translators: 1: provided mode, 2: valid modes list */
					__( 'Unknown mode "%1$s". Falling back to "mixed". Valid modes: %2$s.', 'accessibility-checker-seed-issues' ),
					$mode,
					implode( ', ', self::SUPPORTED_MODES )
				)
			);
			$mode = 'mixed';
		}

		$post_ids   = $this->parse_id_list( $arguments['post-ids'] ?? '' );
		$rule_slugs = $this->parse_slug_list( $arguments['rule-slugs'] ?? '' );

		// ── Load seed data ───────────────────────────────────────────────────

		$states = $this->resolve_state_sequence( $mode );
		$posts  = ! empty( $post_ids ) ? $post_ids : $this->load_post_ids();
		$rules  = $this->load_rules( $rule_slugs );

		$this->abort_if( empty( $posts ),
			__( 'No posts found to seed against. Pass --post-ids=<ids> or publish at least one post.', 'accessibility-checker-seed-issues' )
		);

		$this->abort_if( empty( $rules ),
			__( 'No issue rules found. Check that Accessibility Checker rules are registered.', 'accessibility-checker-seed-issues' )
		);

		// ── Insert rows ──────────────────────────────────────────────────────

		$object_pool = $this->get_object_pool();
		$user_id     = max( 1, (int) get_current_user_id() );
		$site_id     = (string) get_current_blog_id();
		$now         = function_exists( 'edac_get_current_utc_datetime' )
			? edac_get_current_utc_datetime()
			: gmdate( 'Y-m-d H:i:s' );

		$inserted = 0;
		$failed   = 0;

		( $this->wp_cli )::log(
			sprintf(
				/* translators: 1: count, 2: mode */
				__( 'Seeding %1$d rows in "%2$s" mode…', 'accessibility-checker-seed-issues' ),
				$count,
				$mode
			)
		);

		for ( $i = 0; $i < $count; $i++ ) {
			$post_id = (int) $posts[ $i % count( $posts ) ];
			$rule    = $rules[ $i % count( $rules ) ];
			$state   = $states[ $i % count( $states ) ];
			$object  = $object_pool[ $i % count( $object_pool ) ] . ' #' . ( $i + 1 );
			$post    = get_post( $post_id );

			if ( ! $post ) {
				if ( $this->debug ) {
					( $this->wp_cli )::debug( sprintf( 'Skipping missing post ID %d.', $post_id ) );
				}
				++$failed;
				continue;
			}

			$row = [
				'postid'            => $post_id,
				'siteid'            => $site_id,
				'type'              => $post->post_type,
				'landmark'          => $this->get_landmark_for_index( $i ),
				'landmark_selector' => $this->get_landmark_selector_for_index( $i ),
				'selector'          => sprintf( '.edacp-seed-%d-%s', $i + 1, sanitize_key( $rule['slug'] ) ),
				'ancestry'          => sprintf( 'body > main > section:nth-of-type(%d)', ( $i % 5 ) + 1 ),
				'xpath'             => sprintf( '//main/section[%d]/*[1]', ( $i % 5 ) + 1 ),
				'rule'              => $rule['slug'],
				'ruletype'          => $rule['rule_type'],
				'object'            => $object,
				'recordcheck'       => 1,
				'user'              => $user_id,
				'ignre'             => $state['ignre'],
				'ignre_global'      => $state['ignre_global'],
				'ignre_user'        => $state['ignre'] ? $user_id : null,
				'ignre_date'        => $state['ignre'] ? $now : null,
				'ignre_reason'      => $state['ignre'] ? 'seeded via wp-cli' : null,
				'ignre_comment'     => $state['ignre'] ? sprintf( 'Seeded %s issue row #%d', $mode, $i + 1 ) : null,
			];

			$result = $wpdb->insert( $table_name, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			if ( false === $result ) {
				if ( $this->debug ) {
					( $this->wp_cli )::debug( sprintf( 'Insert failed for row %d: %s', $i + 1, $wpdb->last_error ) );
				}
				++$failed;
				continue;
			}

			++$inserted;
			if ( 0 === $inserted % 50 ) {
				( $this->wp_cli )::log(
					sprintf(
						/* translators: %d: number of rows seeded so far */
						__( '  …%d rows seeded', 'accessibility-checker-seed-issues' ),
						$inserted
					)
				);
			}
		}

		( $this->wp_cli )::success(
			sprintf(
				/* translators: 1: inserted count, 2: table name, 3: failed count */
				__( 'Seeded %1$d issue rows into %2$s (%3$d skipped/failed).', 'accessibility-checker-seed-issues' ),
				$inserted,
				$table_name,
				$failed
			)
		);
	}

	// ─── Private helpers ─────────────────────────────────────────────────────

	/**
	 * Call WP_CLI::error() and return (the error call throws internally).
	 *
	 * @param bool   $condition If true, abort.
	 * @param string $message   Human-readable error message.
	 * @return void
	 * @throws ExitException Via WP_CLI::error().
	 */
	private function abort_if( bool $condition, string $message ): void {
		if ( $condition ) {
			( $this->wp_cli )::error( $message );
		}
	}

	/**
	 * Parse a comma-separated list of integer IDs.
	 *
	 * @param string $value Raw input.
	 * @return int[]
	 */
	private function parse_id_list( string $value ): array {
		if ( '' === trim( $value ) ) {
			return [];
		}
		$ids = array_map( 'absint', preg_split( '/\s*,\s*/', $value ) );
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Parse a comma-separated list of rule slugs.
	 *
	 * @param string $value Raw input.
	 * @return string[]
	 */
	private function parse_slug_list( string $value ): array {
		if ( '' === trim( $value ) ) {
			return [];
		}
		$slugs = array_map( 'sanitize_key', preg_split( '/\s*,\s*/', $value ) );
		return array_values( array_unique( array_filter( $slugs ) ) );
	}

	/**
	 * Load up to 200 published post IDs from the database.
	 *
	 * @return int[]
	 */
	private function load_post_ids(): array {
		$posts = get_posts(
			[
				'post_type'              => 'any',
				'post_status'            => 'publish',
				'posts_per_page'         => 200,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);
		return array_map( 'absint', (array) $posts );
	}

	/**
	 * Load and optionally filter the registered accessibility rules.
	 *
	 * @param string[] $rule_slugs If non-empty, only these slugs are kept.
	 * @return array<int, array<string, mixed>>
	 */
	private function load_rules( array $rule_slugs ): array {
		$rules = edac_register_rules();
		if ( ! is_array( $rules ) ) {
			return [];
		}

		// Only keep rules that have slug + rule_type and are error/warning types.
		$rules = array_values(
			array_filter(
				$rules,
				static function ( $rule ): bool {
					return isset( $rule['slug'], $rule['rule_type'] )
						&& in_array( $rule['rule_type'], [ 'error', 'warning' ], true );
				}
			)
		);

		if ( ! empty( $rule_slugs ) ) {
			$rules = array_values(
				array_filter(
					$rules,
					static function ( $rule ) use ( $rule_slugs ): bool {
						return in_array( $rule['slug'], $rule_slugs, true );
					}
				)
			);
		}

		return $rules;
	}

	/**
	 * Build the state sequence for a given mode.
	 *
	 * @param string $mode One of mixed|open|dismissed|global.
	 * @return array<int, array{ignre: int, ignre_global: int}>
	 */
	private function resolve_state_sequence( string $mode ): array {
		switch ( $mode ) {
			case 'open':
				return [ [ 'ignre' => 0, 'ignre_global' => 0 ] ];
			case 'dismissed':
				return [ [ 'ignre' => 1, 'ignre_global' => 0 ] ];
			case 'global':
				return [ [ 'ignre' => 1, 'ignre_global' => 1 ] ];
			default: // mixed
				return [
					[ 'ignre' => 0, 'ignre_global' => 0 ],
					[ 'ignre' => 1, 'ignre_global' => 0 ],
					[ 'ignre' => 1, 'ignre_global' => 1 ],
				];
		}
	}

	/**
	 * Rotating landmark values for variety.
	 *
	 * @param int $index Seed index.
	 * @return string
	 */
	private function get_landmark_for_index( int $index ): string {
		$landmarks = [ 'main', 'header', 'nav', 'footer', 'aside' ];
		return $landmarks[ $index % count( $landmarks ) ];
	}

	/**
	 * Rotating landmark selectors for variety.
	 *
	 * @param int $index Seed index.
	 * @return string
	 */
	private function get_landmark_selector_for_index( int $index ): string {
		$selectors = [ 'main.site-main', 'header.site-header', 'nav.main-navigation', 'footer.site-footer', 'aside.sidebar' ];
		return $selectors[ $index % count( $selectors ) ];
	}

	/**
	 * Pool of realistic-looking HTML snippets to use as issue objects.
	 *
	 * @return string[]
	 */
	private function get_object_pool(): array {
		return [
			'<img src="https://example.com/images/seed-hero.jpg" alt="">',
			'<a href="https://example.com">Click here</a>',
			'<button type="button"><span>Submit</span></button>',
			'<form><input type="text" placeholder="Name"></form>',
			'<iframe src="https://example.com/embed"></iframe>',
			'<svg role="img" aria-label="Icon"><title>Icon</title></svg>',
			'<video controls><source src="https://example.com/video.mp4" type="video/mp4"></video>',
			'<p></p>',
		];
	}

	/**
	 * Enable debug output if WP-CLI was started with --debug.
	 *
	 * @return void
	 */
	private function maybe_enable_debug(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$runner = \WP_CLI::get_runner();
			if ( ! empty( $runner->config['debug'] ) ) {
				$this->debug = true;
			}
		}
	}
}
