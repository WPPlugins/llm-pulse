<?php
/**
 * WP-CLI: wp llmpulse <command>.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Cli;

use LLMPulse\Admin\Setup;
use LLMPulse\Api\Api;
use LLMPulse\Api\ApiError;
use LLMPulse\Api\Client;
use LLMPulse\Content\CitationSync;
use LLMPulse\Content\Importer;
use LLMPulse\Seo\LlmsTxt;
use LLMPulse\Support\Crypto;
use LLMPulse\Support\Errors;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Metrics;
use LLMPulse\Support\Settings;
use LLMPulse\Tracking\Drain;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Manage LLM Pulse from the command line.
 */
class Command {

	/**
	 * Shows the connection status.
	 *
	 * ## EXAMPLES
	 *
	 *     wp llmpulse status
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function status( $args, $assoc ) {
		$rows = array(
			array( 'field' => 'connected', 'value' => Settings::is_connected() ? 'yes' : 'no' ),
			array( 'field' => 'auth_mode', 'value' => Settings::get( 'auth_mode' ) ),
			array( 'field' => 'api_base', 'value' => Settings::api_base() ),
			array( 'field' => 'project', 'value' => Settings::project_id() . ' ' . Settings::get( 'project_name' ) ),
			array( 'field' => 'key', 'value' => Settings::api_key() ? Crypto::mask( Settings::api_key() ) : '-' ),
			array( 'field' => 'llms_txt', 'value' => Settings::get( 'llms_txt_mode' ) . ' / ' . LlmsTxt::source() ),
		);
		if ( Settings::is_connected() ) {
			try {
				$account = Api::fresh( '/account' );
				$rows[]  = array( 'field' => 'plan', 'value' => isset( $account['plan_name'] ) ? $account['plan_name'] : '' );
			} catch ( ApiError $e ) {
				$rows[] = array( 'field' => 'error', 'value' => $e->error_code );
			}
		}
		WP_CLI\Utils\format_items( isset( $assoc['format'] ) ? $assoc['format'] : 'table', $rows, array( 'field', 'value' ) );
	}

	/**
	 * Connects with an API key and a project.
	 *
	 * ## OPTIONS
	 *
	 * --key=<key>
	 * : LLM Pulse API key.
	 *
	 * [--project=<id>]
	 * : Project id. Default: the project matching this site's domain.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function connect( $args, $assoc ) {
		$client = new Client( (string) $assoc['key'], 'rest' );
		try {
			$client->get( '/ping' );
			$projects = Setup::projects( $client );
		} catch ( ApiError $e ) {
			WP_CLI::error( $e->error_code . ': ' . Errors::describe( $e )['message'] );
		}
		$id = isset( $assoc['project'] ) ? (int) $assoc['project'] : 0;
		if ( ! $id ) {
			$match = Setup::match_project( $projects );
			if ( ! $match ) {
				WP_CLI\Utils\format_items( 'table', $projects, array( 'id', 'name', 'url' ) );
				WP_CLI::error( 'No project matches this site. Pass --project=<id>.' );
			}
			$id = (int) $match['id'];
		}
		Settings::set_api_key( (string) $assoc['key'] );
		Settings::update( array( 'auth_mode' => 'api_key' ) );
		Setup::save_project( $client, $id );
		WP_CLI::success( sprintf( 'Connected to project %d (%s).', $id, Settings::get( 'project_name' ) ) );
	}

	/**
	 * Disconnects LLM Pulse.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function disconnect( $args, $assoc ) {
		Settings::disconnect();
		Api::purge();
		WP_CLI::success( 'Disconnected.' );
	}

	/**
	 * Lists the projects the credentials can see.
	 *
	 * @subcommand projects
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function projects( $args, $assoc ) {
		$this->guard();
		$data = Api::fresh( '/dimensions/projects' );
		WP_CLI\Utils\format_items( isset( $assoc['format'] ) ? $assoc['format'] : 'table', $data['projects'], array( 'id', 'name', 'brand_name', 'tracked' ) );
	}

	/**
	 * Shows the KPIs.
	 *
	 * ## OPTIONS
	 *
	 * [--range=<days>]
	 * : 7, 30, 90 or 365. Default 30.
	 *
	 * [--model=<model>]
	 * : AI model filter.
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function metrics( $args, $assoc ) {
		$this->guard();
		$q = array(
			'metrics'     => 'visibility,ai_visibility_score,mentions,citations,citation_rate,avg_mention_position',
			'range'       => isset( $assoc['range'] ) ? (int) $assoc['range'] : 30,
			'granularity' => \LLMPulse\Support\Metrics::granularity_for( isset( $assoc['range'] ) ? (int) $assoc['range'] : 30 ),
			'brand_kind'  => 'non_brand',
		);
		if ( ! empty( $assoc['model'] ) ) {
			$q['model'] = $assoc['model'];
		}
		$s    = Api::fresh( '/metrics/summary', $q );
		$sov  = Api::fresh( '/metrics/sov', array( 'range' => $q['range'], 'granularity' => \LLMPulse\Support\Metrics::granularity_for( $q['range'] ), 'brand_kind' => 'non_brand' ) );
		$rows = array();
		foreach ( array( 'visibility', 'ai_visibility_score', 'mentions', 'citations', 'citation_rate', 'avg_mention_position' ) as $m ) {
			$rows[] = array(
				'metric' => I18n::metric( $m ),
				'value'  => Format::metric( $m, Metrics::total( $s, $m ) ),
			);
		}
		$rows[] = array(
			'metric' => I18n::metric( 'share_of_voice' ),
			'value'  => Format::percent( Metrics::project_sov( $sov )['share'] ),
		);
		WP_CLI\Utils\format_items( isset( $assoc['format'] ) ? $assoc['format'] : 'table', $rows, array( 'metric', 'value' ) );
	}

	/**
	 * Lists or adds prompts.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list or add.
	 *
	 * [<text>...]
	 * : Prompts to add.
	 *
	 * [--country=<code>]
	 * : Country (add). Default: the project's.
	 *
	 * [--language=<code>]
	 * : Language (add). Default: the project's.
	 *
	 * [--format=<format>]
	 * : table, json or csv (list).
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function prompts( $args, $assoc ) {
		$this->guard();
		$action = array_shift( $args );
		if ( 'add' === $action ) {
			$result = Api::post(
				'/prompts',
				array(
					'project_id'    => Api::pid(),
					'prompts'       => $args,
					'country_code'  => isset( $assoc['country'] ) ? $assoc['country'] : Settings::get( 'project_country', 'US' ),
					'language_code' => isset( $assoc['language'] ) ? $assoc['language'] : Settings::get( 'project_language', 'en' ),
				)
			);
			WP_CLI::success( sprintf( 'Created %d prompt(s).', isset( $result['created'] ) ? (int) $result['created'] : count( $args ) ) );
			return;
		}
		$data = Api::fresh( '/metrics/prompt_summary', array( 'range' => 30, 'per_page' => 100, 'sort' => 'mention_rate' ) );
		WP_CLI\Utils\format_items( isset( $assoc['format'] ) ? $assoc['format'] : 'table', $data['data'], array( 'prompt_id', 'prompt_text', 'responses', 'mentions', 'mention_rate' ) );
	}

	/**
	 * Syncs AI citations of the site's URLs into post meta.
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function sync( $args, $assoc ) {
		$this->guard();
		$summary = CitationSync::run();
		if ( ! empty( $summary['error'] ) ) {
			WP_CLI::error( $summary['error'] );
		}
		WP_CLI::success( sprintf( '%d cited URLs, %d mapped to posts.', $summary['urls'], $summary['mapped'] ) );
	}

	/**
	 * Manages llms.txt.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : sync (from LLM Pulse), local (generate from the site) or show (default).
	 *
	 * [--report=<id>]
	 * : llms.txt report id (sync).
	 *
	 * @subcommand llms-txt
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function llms_txt( $args, $assoc ) {
		$action = isset( $args[0] ) ? $args[0] : 'show';
		if ( 'sync' === $action ) {
			$this->guard();
			Settings::update( array( 'llms_txt_mode' => 'llmpulse' ) );
			if ( ! LlmsTxt::sync( isset( $assoc['report'] ) ? (int) $assoc['report'] : 0 ) ) {
				WP_CLI::error( 'No completed llms.txt report found.' );
			}
			WP_CLI::success( 'llms.txt synced from LLM Pulse.' );
			return;
		}
		if ( 'local' === $action ) {
			$files = LlmsTxt::generate_local();
			LlmsTxt::store(
				array(
					'main'   => $files['main'],
					'full'   => $files['full'],
					'source' => 'local',
				)
			);
			Settings::update( array( 'llms_txt_mode' => 'local' ) );
			WP_CLI::success( 'llms.txt generated from the site content.' );
			return;
		}
		WP_CLI::line( LlmsTxt::content( 'main' ) );
	}

	/**
	 * GEO Writer: create, get or import a task.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : create, get, import or list.
	 *
	 * [<id>]
	 * : Task id (get, import).
	 *
	 * [--type=<type>]
	 * : brief, create, update, pr_insights or custom.
	 *
	 * [--topic=<topic>]
	 * : Custom topic.
	 *
	 * [--prompt-id=<id>]
	 * : Prompt id. (Not --prompt, which is a global WP-CLI flag.)
	 *
	 * [--language=<code>]
	 * : Output language.
	 *
	 * [--wait]
	 * : Wait until the task completes.
	 *
	 * @subcommand geo-writer
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function geo_writer( $args, $assoc ) {
		$this->guard();
		$action = array_shift( $args );
		if ( 'list' === $action ) {
			$data = Api::fresh( '/intelligence_tasks', array( 'per_page' => 50 ) );
			WP_CLI\Utils\format_items( 'table', $data['data'], array( 'id', 'public_id', 'task_type', 'status', 'title' ) );
			return;
		}
		if ( 'create' === $action ) {
			$body = array(
				'project_id' => Api::pid(),
				'task_type'  => isset( $assoc['type'] ) ? $assoc['type'] : 'create',
			);
			if ( ! empty( $assoc['prompt-id'] ) ) {
				$body['prompt_id'] = (int) $assoc['prompt-id'];
			}
			if ( ! empty( $assoc['topic'] ) ) {
				$body['custom_topic'] = $assoc['topic'];
			}
			if ( ! empty( $assoc['language'] ) ) {
				$body['output_language_code'] = $assoc['language'];
			}
			$task = Api::post( '/intelligence_tasks', $body );
			$id   = \LLMPulse\Api\Api::task_ref( $task );
			WP_CLI::success( 'Task ' . $id . ' created (' . $task['status'] . ').' );
			if ( isset( $assoc['wait'] ) ) {
				$this->wait_task( $id );
			}
			return;
		}
		$id = isset( $args[0] ) ? $args[0] : '';
		if ( 'import' === $action ) {
			$task = Api::fresh( '/intelligence_tasks/' . rawurlencode( $id ) );
			$post = Importer::create_draft( $task );
			if ( is_wp_error( $post ) ) {
				WP_CLI::error( $post->get_error_message() );
			}
			WP_CLI::success( 'Draft ' . $post . ' created: ' . get_edit_post_link( $post, 'raw' ) );
			return;
		}
		$task = Api::fresh( '/intelligence_tasks/' . rawurlencode( $id ) );
		WP_CLI::line( wp_json_encode( $task, JSON_PRETTY_PRINT ) );
	}

	/**
	 * Polls a task until it completes.
	 *
	 * @param string $id Task id.
	 */
	private function wait_task( $id ) {
		for ( $i = 0; $i < 120; $i++ ) {
			$task = Api::fresh( '/intelligence_tasks/' . rawurlencode( $id ) );
			// Only pending and processing tasks are still being written; a failed one is "blocked".
			if ( ! in_array( $task['status'], array( 'pending', 'processing' ), true ) ) {
				WP_CLI::success( 'Task ' . $id . ' is ' . $task['status'] . '.' );
				return;
			}
			sleep( 3 );
		}
		WP_CLI::warning( 'Still running.' );
	}

	/**
	 * Sends any API request (REST paths, or an MCP tool with --tool).
	 *
	 * ## OPTIONS
	 *
	 * <method>
	 * : GET, POST, PATCH, PUT or DELETE.
	 *
	 * <path>
	 * : Path under /api/v1, e.g. /metrics/summary.
	 *
	 * [--data=<json>]
	 * : JSON query (GET/DELETE) or body.
	 *
	 * [--project]
	 * : Add the connected project_id.
	 *
	 * ## EXAMPLES
	 *
	 *     wp llmpulse api GET /dimensions/models --project
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function api( $args, $assoc ) {
		$this->guard();
		list( $method, $path ) = $args;
		$data = isset( $assoc['data'] ) ? json_decode( $assoc['data'], true ) : array();
		$data = is_array( $data ) ? $data : array();
		if ( isset( $assoc['project'] ) ) {
			$data['project_id'] = Api::pid();
		}
		try {
			$method = strtoupper( $method );
			$result = in_array( $method, array( 'GET', 'DELETE' ), true ) ? Api::client()->request( $method, $path, $data ) : Api::client()->request( $method, $path, array(), $data );
			WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		} catch ( ApiError $e ) {
			WP_CLI::error( $e->error_code . ' (' . $e->status . ')' );
		}
	}

	/**
	 * Clears cached API data.
	 *
	 * @subcommand cache-clear
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function cache_clear( $args, $assoc ) {
		Api::purge();
		WP_CLI::success( 'Cache cleared.' );
	}

	/**
	 * Forwards pending AI crawler hits to the log drain now.
	 *
	 * @subcommand drain-flush
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function drain_flush( $args, $assoc ) {
		$result = Drain::flush();
		WP_CLI::success( sprintf( 'Sent %d hit(s), HTTP %d.', $result['sent'], $result['status'] ) );
	}

	/**
	 * Sends the weekly digest now.
	 *
	 * @subcommand digest
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function digest( $args, $assoc ) {
		$this->guard();
		\LLMPulse\Notifications\Digest::send( true ) ? WP_CLI::success( 'Digest sent.' ) : WP_CLI::error( 'Digest not sent.' );
	}

	/**
	 * SEO toolkit: status, features, traffic light, redirects and import.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : status | enable | disable | analyze | redirect | redirects | import | health
	 *
	 * [<args>...]
	 * : Feature keys for enable/disable; "<from> <to> [code]" for redirect; a source (yoast, rankmath, aioseo, seopress, tsf, redirection) for import.
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * [--overwrite]
	 * : import: replace values and redirects already set in LLM Pulse.
	 *
	 * ## EXAMPLES
	 *
	 *     wp llmpulse seo status
	 *     wp llmpulse seo enable analysis meta schema
	 *     wp llmpulse seo analyze
	 *     wp llmpulse seo redirect /old-page /new-page 301
	 *     wp llmpulse seo import yoast
	 *     wp llmpulse seo import rankmath --overwrite
	 *
	 * @param array $args  Args.
	 * @param array $assoc Assoc args.
	 */
	public function seo( $args, $assoc ) {
		$action = array_shift( $args );
		$format = isset( $assoc['format'] ) ? $assoc['format'] : 'table';
		$tk     = '\LLMPulse\Seo\Toolkit\Toolkit';
		switch ( $action ) {
			case 'status':
				$rows = array();
				foreach ( $tk::features() as $key => $f ) {
					$owner  = 'augment' === $key ? '' : \LLMPulse\Seo\Toolkit\Compat::owner( $key );
					$rows[] = array(
						'feature' => $key,
						'name'    => $f[0],
						'wanted'  => $tk::wanted( $key ) ? 'yes' : 'no',
						'running' => $tk::active( $key ) ? 'yes' : 'no',
						'owner'   => $owner,
					);
				}
				WP_CLI\Utils\format_items( $format, $rows, array( 'feature', 'name', 'wanted', 'running', 'owner' ) );
				break;
			case 'enable':
			case 'disable':
				$o = $tk::options();
				foreach ( $args as $key ) {
					if ( ! isset( $tk::features()[ $key ] ) ) {
						WP_CLI::error( "Unknown feature: {$key}" );
					}
					$o['enabled'][ $key ] = 'enable' === $action;
				}
				$tk::save( array( 'enabled' => $o['enabled'] ) );
				WP_CLI::success( ucfirst( $action ) . 'd: ' . implode( ', ', $args ) );
				break;
			case 'analyze':
				$n = \LLMPulse\Seo\Toolkit\Analysis::analyze_all( 5000 );
				$d = \LLMPulse\Seo\Toolkit\Analysis::distribution( \LLMPulse\Seo\Toolkit\Analysis::META_GEO );
				$s = \LLMPulse\Seo\Toolkit\Analysis::distribution( \LLMPulse\Seo\Toolkit\Analysis::META_SEO );
				WP_CLI::success( sprintf( '%d pages analyzed. GEO average %s (good %d, needs work %d, poor %d). SEO average %s (good %d, needs work %d, poor %d).', $n, $d['avg'], $d['good'], $d['ok'], $d['bad'], $s['avg'], $s['good'], $s['ok'], $s['bad'] ) );
				break;
			case 'redirect':
				if ( count( $args ) < 2 ) {
					WP_CLI::error( 'Usage: wp llmpulse seo redirect <from> <to> [code]' );
				}
				$id = \LLMPulse\Seo\Toolkit\Redirects::save(
					array(
						'source' => $args[0],
						'target' => $args[1],
						'code'   => isset( $args[2] ) ? (int) $args[2] : 301,
						'origin' => 'cli',
					)
				);
				is_wp_error( $id ) ? WP_CLI::error( $id->get_error_message() ) : WP_CLI::success( "Redirect #{$id} saved." );
				break;
			case 'redirects':
				$list = \LLMPulse\Seo\Toolkit\Redirects::rules( 1, 1000 );
				WP_CLI\Utils\format_items( $format, $list['rows'], array( 'id', 'source', 'match_type', 'target', 'code', 'hits' ) );
				break;
			case 'import':
				$source = isset( $args[0] ) ? $args[0] : '';
				if ( ! isset( \LLMPulse\Seo\Toolkit\Import::names()[ $source ] ) ) {
					WP_CLI::error( 'Source must be one of: ' . implode( ', ', array_keys( \LLMPulse\Seo\Toolkit\Import::names() ) ) );
				}
				$overwrite = ! empty( $assoc['overwrite'] );
				$posts     = isset( \LLMPulse\Seo\Toolkit\Import::post_keys()[ $source ] ) ? \LLMPulse\Seo\Toolkit\Import::import_posts( $source, $overwrite ) : 0;
				$settings  = \LLMPulse\Seo\Toolkit\Import::import_settings( $source, $overwrite );
				$red       = \LLMPulse\Seo\Toolkit\Import::import_redirects( $source, $overwrite );
				if ( $red['kept'] || $red['errors'] ) {
					WP_CLI::log( sprintf( 'Redirects: %d already set in LLM Pulse and kept (--overwrite replaces them), %d rejected.', $red['kept'], $red['errors'] ) );
				}
				WP_CLI::success( sprintf( 'Imported %d pages, %d settings and %d redirects.', $posts, $settings, $red['added'] ) );
				break;
			case 'health':
				$checks = \LLMPulse\Seo\Toolkit\Health::checks();
				WP_CLI\Utils\format_items( $format, $checks, array( 'id', 'status', 'label' ) );
				WP_CLI::log( 'Score: ' . \LLMPulse\Seo\Toolkit\Health::score( $checks ) );
				break;
			default:
				WP_CLI::error( 'Unknown action. See: wp help llmpulse seo' );
		}
	}

	/**
	 * Fails unless connected.
	 */
	private function guard() {
		if ( ! Settings::is_connected() ) {
			WP_CLI::error( 'LLM Pulse is not connected. Run: wp llmpulse connect --key=<key>' );
		}
		// An API refusal (not found, invalid value, rate limit...) ends the command
		// with its message instead of a PHP fatal error and a stack trace.
		set_exception_handler(
			static function ( $e ) {
				if ( $e instanceof ApiError ) {
					WP_CLI::error( $e->error_code . ': ' . Errors::describe( $e )['message'] );
				}
				throw $e;
			}
		);
	}
}
