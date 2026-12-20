<?php
/**
 * SEO: one place for the basics, every feature off until the site owner turns
 * it on, and nothing printed twice when another SEO plugin is active. Health
 * score, titles and meta, social and verification, structured data (automatic
 * and custom JSON-LD), llms.txt, robots.txt with a tester, redirects and a 404
 * monitor, a bulk editor, image alt texts, an importer and a head inspector.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin\Pages;

use LLMPulse\Admin\Actions;
use LLMPulse\Admin\Notices;
use LLMPulse\Admin\Page;
use LLMPulse\Admin\View;
use LLMPulse\Seo\Toolkit\Analysis;
use LLMPulse\Seo\Toolkit\Compat;
use LLMPulse\Seo\Toolkit\SiteFiles;
use LLMPulse\Seo\Toolkit\CustomSchema;
use LLMPulse\Seo\Toolkit\EditorPanel;
use LLMPulse\Seo\Toolkit\Feed;
use LLMPulse\Seo\Toolkit\Health;
use LLMPulse\Seo\Toolkit\Import;
use LLMPulse\Seo\Toolkit\IndexNow;
use LLMPulse\Seo\Toolkit\Meta;
use LLMPulse\Seo\Toolkit\PostFields;
use LLMPulse\Seo\Toolkit\Redirects;
use LLMPulse\Seo\Toolkit\RobotsTxt;
use LLMPulse\Seo\Toolkit\Schema;
use LLMPulse\Seo\Toolkit\Toolkit;
use LLMPulse\Seo\Toolkit\Verification;
use LLMPulse\Support\Capabilities;
use LLMPulse\Support\Format;
use LLMPulse\Support\Url;
use LLMPulse\Tracking\Bots;

defined( 'ABSPATH' ) || exit;

/**
 * SEO page.
 */
final class SeoToolkit extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'seo';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'SEO', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function capability() {
		return Capabilities::MANAGE;
	}

	/** @inheritDoc */
	public function needs_connection() {
		return false;
	}

	/** @inheritDoc */
	public function tabs() {
		return array(
			'overview'  => __( 'Overview', 'llm-pulse' ),
			'content'   => __( 'Traffic light', 'llm-pulse' ),
			'titles'    => __( 'Titles and meta', 'llm-pulse' ),
			'social'    => __( 'Social and verification', 'llm-pulse' ),
			'schema'    => __( 'Structured data', 'llm-pulse' ),
			'llms'      => 'llms.txt',
			'robots'    => 'robots.txt',
			'redirects' => __( 'Redirects and 404', 'llm-pulse' ),
			'bulk'      => __( 'Bulk editor', 'llm-pulse' ),
			'images'    => __( 'Image alt texts', 'llm-pulse' ),
			'code'      => __( 'Verification files and ads.txt', 'llm-pulse' ),
			'import'    => __( 'Import', 'llm-pulse' ),
			'inspect'   => __( 'Inspect a page', 'llm-pulse' ),
		);
	}

	/**
	 * Actions.
	 *
	 * @return array
	 */
	public static function actions() {
		$m = Capabilities::MANAGE;
		$w = Capabilities::WRITE;
		return array(
			'seo_features'        => array( $m, array( __CLASS__, 'save_features' ) ),
			'seo_titles'          => array( $m, array( __CLASS__, 'save_titles' ) ),
			'seo_social'          => array( $m, array( __CLASS__, 'save_social' ), array( 'facebook_page' => 'url', 'verification' => 'verification' ) ),
			'seo_schema'          => array( $m, array( __CLASS__, 'save_schema' ), array( 'custom_schema' => 'plain' ) ),
			'seo_robots_txt'      => array( $m, array( __CLASS__, 'save_robots_txt' ), array( 'robots_txt' => 'plain' ) ),
			'seo_redirect_save'   => array( $m, array( __CLASS__, 'save_redirect' ), array( 'source' => 'plain', 'target' => 'plain' ) ),
			'seo_redirect_delete' => array( $m, array( __CLASS__, 'delete_redirect' ) ),
			'seo_redirect_opts'   => array( $m, array( __CLASS__, 'save_redirect_options' ) ),
			'seo_redirect_csv'    => array( $m, array( __CLASS__, 'import_redirect_csv' ), array( 'csv' => 'plain' ) ),
			'seo_redirect_export' => array( $m, array( __CLASS__, 'export_redirects' ) ),
			'seo_404_redirect'    => array( $m, array( __CLASS__, 'redirect_404' ), array( 'target' => 'plain' ) ),
			'seo_404_clear'       => array( $m, array( __CLASS__, 'clear_404' ) ),
			'seo_bulk'            => array( $w, array( __CLASS__, 'save_bulk' ) ),
			'seo_alt'             => array( $w, array( __CLASS__, 'save_alt' ) ),
			'seo_import'          => array( $m, array( __CLASS__, 'run_import' ) ),
			'seo_indexnow'        => array( $m, array( __CLASS__, 'indexnow_now' ) ),
			'seo_analyze_all'     => array( $w, array( __CLASS__, 'analyze_all' ) ),
			'seo_files'           => array( $m, array( __CLASS__, 'save_files' ), array( 'ads_txt' => 'plain', 'app_ads_txt' => 'plain' ) ),
		);
	}

	/** @inheritDoc */
	protected function content() {
		$method = 'tab_' . $this->current_tab();
		if ( method_exists( $this, $method ) ) {
			$this->{$method}();
		}
	}

	/**
	 * Notice for a tab whose feature another plugin owns or that is off.
	 *
	 * @param string $feature Feature.
	 * @return string Owner.
	 */
	private static function owner_notice( $feature ) {
		$owner = Compat::owner( $feature );
		if ( $owner ) {
			/* translators: %s: plugin name. */
			echo '<div class="llmpulse-error llmpulse-error--info"><p>' . esc_html( sprintf( __( '%s handles this on your site, so LLM Pulse does not print it. These settings take effect only if you stop using it.', 'llm-pulse' ), $owner ) ) . '</p></div>';
		} elseif ( ! Toolkit::wanted( $feature ) ) {
			$features = Toolkit::features();
			/* translators: %s: feature name. */
			echo '<div class="llmpulse-error llmpulse-error--warning"><p>' . esc_html( sprintf( __( '"%s" is off. Turn it on in the Overview tab for these settings to take effect.', 'llm-pulse' ), $features[ $feature ][0] ) ) . ' <a href="' . esc_url( View::page_url( 'seo' ) ) . '">' . esc_html__( 'Overview', 'llm-pulse' ) . '</a></p></div>';
		}
		return $owner;
	}

	/**
	 * Overview: health score, checklist and feature toggles.
	 */
	private function tab_overview() {
		$checks = Health::checks();
		$score  = Health::score( $checks );
		$active = Compat::active();
		echo '<div class="llmpulse-grid llmpulse-grid--main">';
		$this->section(
			__( 'SEO features, only the ones you want', 'llm-pulse' ),
			static function () use ( $active ) {
				if ( $active ) {
					/* translators: %s: plugin names. */
					echo '<div class="llmpulse-error llmpulse-error--info"><p>' . esc_html( sprintf( __( '%s is active. LLM Pulse never prints what it already handles: those features stay off here, and "Enrich your SEO plugin" adds what LLM Pulse knows to its output instead.', 'llm-pulse' ), implode( ', ', $active ) ) ) . '</p></div>';
				} else {
					echo '<p>' . esc_html__( 'No other SEO plugin is active. Turn on the basics you need: everything is off until you do.', 'llm-pulse' ) . '</p>';
				}
				$o = Toolkit::options();
				View::form_start( 'seo_features', array( 'id' => 'llmpulse-seo-features' ) );
				$features = Toolkit::features();
				foreach ( Toolkit::groups() as $group => $group_label ) {
					echo '<h3>' . esc_html( $group_label ) . '</h3><table class="widefat striped llmpulse-table llmpulse-feature-table"><tbody>';
					foreach ( $features as $key => $f ) {
						if ( $f[3] !== $group ) {
							continue;
						}
						$owner  = 'augment' === $key ? '' : Compat::owner( $key );
						$wanted = ! empty( $o['enabled'][ $key ] );
						echo '<tr data-feature="' . esc_attr( $key ) . '"><td class="llmpulse-check"><input type="checkbox" id="llmpulse-f-' . esc_attr( $key ) . '" name="features[]" value="' . esc_attr( $key ) . '"';
						checked( $wanted && ! $owner, true );
						disabled( (bool) $owner, true );
						echo ' /></td><td><label for="llmpulse-f-' . esc_attr( $key ) . '"><strong>' . esc_html( $f[0] ) . '</strong></label><br><span class="description">' . esc_html( $f[1] ) . '</span></td><td class="llmpulse-nowrap">';
						if ( 'augment' === $key && ! array_intersect_key( $active, array( 'yoast' => 1, 'rankmath' => 1 ) ) ) {
							View::render_badge( __( 'Needs Yoast SEO or Rank Math', 'llm-pulse' ) );
						} elseif ( $owner ) {
							/* translators: %s: plugin name. */
							View::render_badge( sprintf( __( 'Handled by %s', 'llm-pulse' ), $owner ), 'info' );
						} elseif ( $wanted ) {
							View::render_badge( __( 'On', 'llm-pulse' ), 'good' );
						} else {
							View::render_badge( __( 'Off', 'llm-pulse' ) );
						}
						echo '</td></tr>';
					}
					echo '</tbody></table>';
				}
				echo '<p><label><input type="checkbox" name="keep_on_uninstall" value="1"' . checked( ! empty( $o['keep_on_uninstall'] ), true, false ) . ' /> ' . esc_html__( 'Keep SEO titles, descriptions and redirects if LLM Pulse is deleted', 'llm-pulse' ) . '</label></p>';
				View::form_end( __( 'Save', 'llm-pulse' ) );
			},
			array( 'class' => 'llmpulse-span-2' )
		);
		$this->section(
			__( 'SEO health', 'llm-pulse' ),
			static function () use ( $checks, $score ) {
				echo '<div class="llmpulse-seo-score">';
				View::render_score( $score, '', __( 'SEO basics', 'llm-pulse' ) );
				echo '</div>';
				echo '<ul class="llmpulse-health" id="llmpulse-seo-health">';
				$icons = array(
					'good'    => '✓',
					'warning' => '!',
					'bad'     => '×',
				);
				foreach ( $checks as $c ) {
					echo '<li class="is-' . esc_attr( $c['status'] ) . '" data-check="' . esc_attr( $c['id'] ) . '"><span class="llmpulse-health__icon" aria-hidden="true">' . esc_html( $icons[ $c['status'] ] ) . '</span><div><strong>' . esc_html( $c['label'] ) . '</strong>';
					if ( $c['detail'] && 'good' !== $c['status'] ) {
						echo '<br><span class="description">' . esc_html( $c['detail'] ) . '</span>';
					}
					if ( $c['tab'] && 'good' !== $c['status'] ) {
						echo ' <a href="' . esc_url( View::page_url( 'seo', array( 'tab' => $c['tab'] ) ) ) . '">' . esc_html__( 'Fix', 'llm-pulse' ) . '</a>';
					}
					echo '</div></li>';
				}
				echo '</ul>';
			}
		);
		echo '</div>';
		if ( Toolkit::active( 'indexnow' ) ) {
			$this->section(
				__( 'IndexNow', 'llm-pulse' ),
				static function () {
					$o = Toolkit::options();
					/* translators: %s: key file URL. */
					echo '<p>' . esc_html( sprintf( __( 'Key file: %s', 'llm-pulse' ), home_url( '/' . IndexNow::key() . '.txt' ) ) ) . '</p>';
					View::table(
						array(
							'time'   => array(
								'label'  => __( 'When', 'llm-pulse' ),
								'render' => static function ( $r ) {
									return esc_html( Format::ago( $r['time'] ) );
								},
							),
							'count'  => array(
								'label'   => __( 'URLs', 'llm-pulse' ),
								'numeric' => true,
							),
							'status' => array(
								'label'  => __( 'Answer', 'llm-pulse' ),
								'render' => static function ( $r ) {
									return View::badge( 'HTTP ' . (int) $r['status'], $r['status'] >= 200 && $r['status'] < 300 ? 'good' : 'bad' );
								},
							),
						),
						is_array( $o['indexnow_log'] ) ? $o['indexnow_log'] : array(),
						array( 'empty' => __( 'Nothing sent yet. Publishing or updating a page sends it.', 'llm-pulse' ) )
					);
					View::render_action_form( 'seo_indexnow', array(), __( 'Submit the 100 latest pages now', 'llm-pulse' ) );
				}
			);
		}
	}

	/**
	 * Traffic light: SEO and GEO scores of every page.
	 */
	private function tab_content() {
		if ( ! Toolkit::wanted( 'analysis' ) ) {
			$on = array_keys( array_filter( (array) Toolkit::options()['enabled'] ) );
			View::empty_state( __( 'Turn on the SEO and GEO traffic light to score every page: SEO for search engines, GEO for AI assistants.', 'llm-pulse' ), View::action_form( 'seo_features', array( 'features' => array_merge( $on, array( 'analysis' ) ) ), __( 'Turn on', 'llm-pulse' ), array( 'class' => 'button button-primary' ) ) );
			return;
		}
		$geo_d = Analysis::distribution( Analysis::META_GEO );
		$seo_d = Analysis::distribution( Analysis::META_SEO );
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		foreach ( array( 'GEO' => $geo_d, 'SEO' => $seo_d ) as $kind => $d ) {
			$this->section(
				'GEO' === $kind ? __( 'GEO: ready for AI assistants', 'llm-pulse' ) : __( 'SEO: ready for search engines', 'llm-pulse' ),
				static function () use ( $kind, $d ) {
					echo '<div class="llmpulse-lights-summary">';
					View::render_score( $d['avg'], '', __( 'Average', 'llm-pulse' ) );
					echo '<ul>';
					foreach ( array( 'good', 'ok', 'bad', 'none' ) as $st ) {
						echo '<li class="llmpulse-light is-' . esc_attr( $st ) . '"><span class="llmpulse-light__dot" aria-hidden="true"></span>' . esc_html( Analysis::status_label( $st ) ) . ': <strong>' . esc_html( number_format_i18n( $d[ $st ] ) ) . '</strong></li>';
					}
					echo '</ul></div>';
				}
			);
		}
		echo '</div>';
		$paged = $this->paged();
		$sort  = 'seo' === $this->arg( 'sort' ) ? Analysis::META_SEO : Analysis::META_GEO;
		$base  = $this->base_url( array( 'tab' => 'content', 'sort' => $this->arg( 'sort' ) ), false );
		$this->section(
			__( 'Pages to improve first', 'llm-pulse' ),
			static function () use ( $paged, $sort, $base ) {
				echo '<p>' . esc_html__( 'Lowest scores first. Open a page to see its checks in the editor, or run the analysis again after big changes.', 'llm-pulse' ) . ' ';
				echo '<a href="' . esc_url( View::page_url( 'seo', array( 'tab' => 'content', 'sort' => 'geo' ) ) ) . '">' . esc_html__( 'Sort by GEO', 'llm-pulse' ) . '</a> · <a href="' . esc_url( View::page_url( 'seo', array( 'tab' => 'content', 'sort' => 'seo' ) ) ) . '">' . esc_html__( 'Sort by SEO', 'llm-pulse' ) . '</a></p>';
				View::render_action_form( 'seo_analyze_all', array(), __( 'Analyze all published pages', 'llm-pulse' ), array( 'class' => 'button button-primary' ) );
				$query = new \WP_Query(
					array(
						'post_type'      => EditorPanel::post_types(),
						'post_status'    => 'publish',
						'posts_per_page' => 20,
						'paged'          => $paged,
						'meta_key'       => $sort, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- admin report.
						'post__not_in'   => Analysis::excluded_ids(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- a few utility pages.
						'orderby'        => 'meta_value_num',
						'order'          => 'ASC',
					)
				);
				View::table(
					array(
						'page'   => array(
							'label'  => __( 'Page', 'llm-pulse' ),
							'render' => static function ( $p ) {
								return '<a href="' . esc_url( (string) get_edit_post_link( $p->ID ) ) . '"><strong>' . esc_html( get_the_title( $p ) ) . '</strong></a><br><small>' . esc_html( get_post_type_object( $p->post_type )->labels->singular_name ) . '</small>';
							},
						),
						'lights' => array(
							'label'  => __( 'SEO · GEO', 'llm-pulse' ),
							'render' => static function ( $p ) {
								$seo = get_post_meta( $p->ID, Analysis::META_SEO, true );
								$geo = get_post_meta( $p->ID, Analysis::META_GEO, true );
								return Analysis::light( '' === $seo ? null : (int) $seo, 'SEO' ) . ' ' . Analysis::light( '' === $geo ? null : (int) $geo, 'GEO' );
							},
						),
						'fix'    => array(
							'label'  => __( 'First things to fix', 'llm-pulse' ),
							'render' => static function ( $p ) {
								$a     = Analysis::for_post( $p );
								$items = array();
								foreach ( array_merge( $a['geo']['checks'], $a['seo']['checks'] ) as $c ) {
									if ( 'bad' === $c['status'] && count( $items ) < 3 ) {
										$items[] = '<li class="is-bad"><span class="llmpulse-light__dot" aria-hidden="true"></span> ' . esc_html( $c['text'] ) . '</li>';
									}
								}
								return $items ? '<ul class="llmpulse-checks">' . implode( '', $items ) . '</ul>' : '<span class="description">' . esc_html__( 'Nothing critical.', 'llm-pulse' ) . '</span>';
							},
						),
					),
					$query->posts,
					array( 'empty' => __( 'No page analyzed yet: run the analysis.', 'llm-pulse' ) )
				);
				View::pagination( $paged, 20, (int) $query->found_posts, $base );
			}
		);
	}

	/**
	 * Verification files, ads.txt and app-ads.txt.
	 */
	private function tab_code() {
		$o = Toolkit::options();
		$this->section(
			__( 'Verification files and ads.txt', 'llm-pulse' ),
			static function () use ( $o ) {
				if ( ! Toolkit::wanted( 'site_files' ) ) {
					self::owner_notice( 'site_files' );
				}
				View::form_start( 'seo_files', array( 'id' => 'llmpulse-site-files' ) );
				View::field( __( 'Google Search Console HTML file', 'llm-pulse' ), '<input type="text" name="google_html_file" class="regular-text code" value="' . esc_attr( $o['google_html_file'] ) . '" placeholder="google1234567890abcdef.html" />', __( 'The file name Search Console asks you to upload (HTML file method).', 'llm-pulse' ) );
				View::field( __( 'Bing Webmaster Tools BingSiteAuth.xml', 'llm-pulse' ), '<input type="text" name="bing_xml_code" class="regular-text code" value="' . esc_attr( $o['bing_xml_code'] ) . '" placeholder="0123456789ABCDEF0123456789ABCDEF" />', __( 'The code inside the <user> element of the file Bing gives you.', 'llm-pulse' ) );
				$ads_owner = SiteFiles::ads_owner();
				foreach ( array( 'ads_txt' => 'ads.txt', 'app_ads_txt' => 'app-ads.txt' ) as $key => $name ) {
					/* translators: %s: plugin name. */
					$help = $ads_owner ? sprintf( __( 'Managed by %s.', 'llm-pulse' ), $ads_owner ) : ( SiteFiles::physical( $name ) ? __( 'A real file with this name exists and is served instead.', 'llm-pulse' ) : '' );
					View::field( $name, '<textarea name="' . esc_attr( $key ) . '" rows="4" class="large-text code" spellcheck="false" placeholder="google.com, pub-0000000000000000, DIRECT, f08c47fec0942fa0"' . disabled( (bool) $ads_owner, true, false ) . ' aria-label="' . esc_attr( $name ) . '">' . esc_textarea( $o[ $key ] ) . '</textarea>', $help );
				}
				View::form_end( __( 'Save', 'llm-pulse' ) );
				$served = SiteFiles::files();
				if ( $served && Toolkit::active( 'site_files' ) ) {
					echo '<p>' . esc_html__( 'Served now:', 'llm-pulse' ) . ' ';
					$first = true;
					foreach ( array_keys( $served ) as $name ) {
						if ( ! $first ) {
							echo ' · ';
						}
						$first = false;
						echo '<a href="' . esc_url( home_url( '/' . $name ) ) . '" target="_blank" rel="noopener noreferrer"><code>/' . esc_html( $name ) . '</code></a>';
					}
					echo '</p>';
				}
			}
		);
	}

	/**
	 * Titles, descriptions and indexing rules.
	 */
	private function tab_titles() {
		$o = Toolkit::options();
		$this->section(
			__( 'Titles and meta descriptions', 'llm-pulse' ),
			static function () use ( $o ) {
				self::owner_notice( 'meta' );
				View::form_start( 'seo_titles', array( 'id' => 'llmpulse-seo-titles' ) );
				$sample = get_posts(
					array(
						'numberposts' => 1,
						'post_status' => 'publish',
					)
				);
				$title  = $sample ? wp_strip_all_tags( get_the_title( $sample[0] ) ) : __( 'Your post title', 'llm-pulse' );
				/* translators: %s: example title. */
				View::field( __( 'Title of posts and pages', 'llm-pulse' ), '<input type="text" name="title_template" class="regular-text code" value="' . esc_attr( $o['title_template'] ) . '" />', sprintf( __( 'Example: %s', 'llm-pulse' ), Meta::render( (string) $o['title_template'], $title ) ) );
				View::field( __( 'Title of category, tag and author archives', 'llm-pulse' ), '<input type="text" name="archive_template" class="regular-text code" value="' . esc_attr( $o['archive_template'] ) . '" />', sprintf( /* translators: %s: list of variables. */ __( 'Variables: %s.', 'llm-pulse' ), '%title%, %sep%, %site%, %tagline%, %page%' ) );
				$choices = '';
				foreach ( array( '|', '-', '–', '—', '·', '•', '»', '/', ':' ) as $sep ) {
					$choices .= '<label class="llmpulse-sep"><input type="radio" name="separator" value="' . esc_attr( $sep ) . '"' . checked( $o['separator'], $sep, false ) . ' /> <code>' . esc_html( $sep ) . '</code></label> ';
				}
				View::field( __( 'Separator', 'llm-pulse' ), $choices );
				View::field( __( 'Home page title', 'llm-pulse' ), '<input type="text" name="home_title" class="large-text" data-llmpulse-count="60" value="' . esc_attr( $o['home_title'] ) . '" placeholder="' . esc_attr( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) . '" />' );
				View::field( __( 'Home page description', 'llm-pulse' ), '<textarea name="home_description" rows="2" class="large-text" data-llmpulse-count="158" placeholder="' . esc_attr( wp_specialchars_decode( get_bloginfo( 'description' ), ENT_QUOTES ) ) . '">' . esc_textarea( $o['home_description'] ) . '</textarea>' );
				echo '<h3>' . esc_html__( 'Keep thin pages out of search results', 'llm-pulse' ) . '</h3>';
				$rules = array(
					'noindex_date'        => __( 'Date archives', 'llm-pulse' ),
					'noindex_author'      => __( 'Author archives (useful on single-author sites)', 'llm-pulse' ),
					'noindex_tag'         => __( 'Tag archives', 'llm-pulse' ),
					'noindex_paged'       => __( 'Page 2 and beyond of archives', 'llm-pulse' ),
					'noindex_empty_terms' => __( 'Categories and tags with no posts', 'llm-pulse' ),
				);
				foreach ( $rules as $key => $label ) {
					echo '<p><label><input type="checkbox" name="' . esc_attr( $key ) . '" value="1"' . checked( ! empty( $o[ $key ] ), true, false ) . ' /> ' . esc_html( $label ) . '</label></p>';
				}
				echo '<p><label><input type="checkbox" name="redirect_attachment" value="1"' . checked( ! empty( $o['redirect_attachment'] ), true, false ) . ' /> ' . esc_html__( 'Send attachment pages to the post they belong to (or to the file)', 'llm-pulse' ) . '</label></p>';
				echo '<h3>' . esc_html__( 'RSS feed', 'llm-pulse' ) . '</h3>';
				View::field( __( 'Text after each post in feeds', 'llm-pulse' ), '<input type="text" name="feed_after" class="large-text" value="' . esc_attr( $o['feed_after'] ) . '" placeholder="' . esc_attr( Feed::default_text() ) . '" />', sprintf( /* translators: %s: list of variables. */ __( 'Used when "RSS feed protection" is on. Variables: %s.', 'llm-pulse' ), '%post_link%, %site_link%' ) );
				View::form_end( __( 'Save', 'llm-pulse' ) );
			}
		);
	}

	/**
	 * Social cards and webmaster verification.
	 */
	private function tab_social() {
		$o = Toolkit::options();
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'Social sharing', 'llm-pulse' ),
			static function () use ( $o ) {
				self::owner_notice( 'social' );
				View::form_start( 'seo_social', array( 'id' => 'llmpulse-seo-social' ) );
				echo '<input type="hidden" name="part" value="social" />';
				$img = Toolkit::image( (int) $o['og_image'], 'medium' );
				View::field( __( 'Default share image (attachment ID)', 'llm-pulse' ), '<input type="number" min="0" name="og_image" class="small-text" value="' . esc_attr( $o['og_image'] ? $o['og_image'] : '' ) . '" />' . ( $img ? '<br><img src="' . esc_url( $img ) . '" alt="" class="llmpulse-thumb" />' : '' ), __( 'Used when a page has no featured image. 1200 × 630 pixels works everywhere.', 'llm-pulse' ) );
				View::field( __( 'X (Twitter) username', 'llm-pulse' ), '<input type="text" name="twitter_site" class="regular-text" value="' . esc_attr( $o['twitter_site'] ) . '" placeholder="@brand" />' );
				View::field( __( 'Facebook page URL', 'llm-pulse' ), '<input type="url" name="facebook_page" class="regular-text" value="' . esc_attr( $o['facebook_page'] ) . '" />' );
				View::form_end( __( 'Save', 'llm-pulse' ) );
			}
		);
		$this->section(
			__( 'Webmaster tools verification', 'llm-pulse' ),
			static function () use ( $o ) {
				self::owner_notice( 'verification' );
				echo '<p class="description">' . esc_html__( 'Paste the code or the whole meta tag. The tag is added to the home page only.', 'llm-pulse' ) . '</p>';
				View::form_start( 'seo_social', array( 'id' => 'llmpulse-seo-verify' ) );
				echo '<input type="hidden" name="part" value="verification" />';
				$codes = (array) $o['verification'];
				$taken = Verification::taken();
				foreach ( Verification::services() as $key => $s ) {
					/* translators: %s: plugin name. */
					$help = isset( $taken[ $key ] ) ? sprintf( __( '%s also has a code for this service. Both are printed unless they are the same.', 'llm-pulse' ), $taken[ $key ][0] ) : '';
					View::field( $s[0], '<input type="text" name="verification[' . esc_attr( $key ) . ']" class="regular-text code" value="' . esc_attr( isset( $codes[ $key ] ) ? $codes[ $key ] : '' ) . '" aria-label="' . esc_attr( $s[0] ) . '" /> ' . View::external( $s[2], __( 'Get the code', 'llm-pulse' ) ), $help );
				}
				View::form_end( __( 'Save', 'llm-pulse' ) );
				echo '<p class="description">' . esc_html__( 'Prefer the file method? Set the Google HTML file and BingSiteAuth.xml in Verification files and ads.txt.', 'llm-pulse' ) . '</p>';
			}
		);
		echo '</div>';
		$this->section(
			__( 'Google Search Console and Bing Webmaster Tools', 'llm-pulse' ),
			static function () use ( $o ) {
				$codes    = (array) $o['verification'];
				$sitemap  = RobotsTxt::sitemap_url();
				$indexnow = Toolkit::active( 'indexnow' ) ? __( 'On', 'llm-pulse' ) : ( Compat::owner( 'indexnow' ) ? Compat::owner( 'indexnow' ) : __( 'Off', 'llm-pulse' ) );
				$rows     = array(
					array(
						'Google Search Console',
						! empty( $codes['google'] ) || '' !== (string) $o['google_html_file'] || isset( Verification::taken()['google'] ),
						$sitemap,
						'–',
						'https://search.google.com/search-console',
					),
					array(
						'Bing Webmaster Tools',
						! empty( $codes['bing'] ) || '' !== (string) $o['bing_xml_code'] || isset( Verification::taken()['bing'] ),
						$sitemap,
						$indexnow,
						'https://www.bing.com/webmasters',
					),
				);
				echo '<table class="widefat striped llmpulse-table"><thead><tr><th>' . esc_html__( 'Service', 'llm-pulse' ) . '</th><th>' . esc_html__( 'Verification', 'llm-pulse' ) . '</th><th>' . esc_html__( 'Sitemap to submit', 'llm-pulse' ) . '</th><th>IndexNow</th><th></th></tr></thead><tbody>';
				foreach ( $rows as $r ) {
					echo '<tr><td><strong>' . esc_html( $r[0] ) . '</strong></td><td>';
					if ( $r[1] ) {
						View::render_badge( __( 'Ready', 'llm-pulse' ), 'good' );
					} else {
						View::render_badge( __( 'Not set', 'llm-pulse' ) );
					}
					echo '</td><td>' . ( $r[2] ? '<code>' . esc_html( $r[2] ) . '</code>' : '–' ) . '</td><td>' . esc_html( $r[3] ) . '</td><td>';
					View::render_external( $r[4], __( 'Open', 'llm-pulse' ) );
					echo '</td></tr>';
				}
				echo '</tbody></table>';
				echo '<p class="description">' . esc_html__( 'Bing powers ChatGPT search and Microsoft Copilot: verify the site in Bing Webmaster Tools (you can import it from Search Console) and keep IndexNow on so new pages reach them in minutes.', 'llm-pulse' ) . '</p>';
				if ( \LLMPulse\Support\Settings::is_connected() ) {
					echo '<p><a class="button" href="' . esc_url( View::page_url( 'search' ) ) . '">' . esc_html__( 'See Search Console and Bing data in LLM Pulse', 'llm-pulse' ) . '</a></p>';
				}
			}
		);
	}

	/**
	 * Structured data.
	 */
	private function tab_schema() {
		$o = Toolkit::options();
		$this->section(
			__( 'Who is behind the site', 'llm-pulse' ),
			static function () use ( $o ) {
				self::owner_notice( 'schema' );
				View::form_start( 'seo_schema', array( 'id' => 'llmpulse-seo-schema' ) );
				View::field( __( 'The site represents', 'llm-pulse' ), View::select( 'org_type', Schema::org_types(), $o['org_type'] ) );
				View::field( __( 'Name', 'llm-pulse' ), '<input type="text" name="org_name" class="regular-text" value="' . esc_attr( $o['org_name'] ) . '" placeholder="' . esc_attr( Toolkit::org_name() ) . '" />' );
				View::field( __( 'Logo (attachment ID, default: site logo or icon)', 'llm-pulse' ), '<input type="number" min="0" name="org_logo" class="small-text" value="' . esc_attr( $o['org_logo'] ? $o['org_logo'] : '' ) . '" />' );
				View::field( __( 'Description', 'llm-pulse' ), '<textarea name="org_description" rows="2" class="large-text">' . esc_textarea( $o['org_description'] ) . '</textarea>', __( 'One or two sentences on what you do: AI assistants quote it.', 'llm-pulse' ) );
				View::field( __( 'Email', 'llm-pulse' ), '<input type="email" name="org_email" class="regular-text" value="' . esc_attr( $o['org_email'] ) . '" />' );
				View::field( __( 'Phone', 'llm-pulse' ), '<input type="tel" name="org_phone" class="regular-text" value="' . esc_attr( $o['org_phone'] ) . '" />' );
				$a = (array) $o['org_address'];
				$g = (array) $o['org_geo'];
				$v = static function ( $arr, $k ) {
					return isset( $arr[ $k ] ) ? (string) $arr[ $k ] : '';
				};
				echo '<fieldset class="llmpulse-fieldset"><legend>' . esc_html__( 'Address and local business details', 'llm-pulse' ) . '</legend>';
				View::field( __( 'Street', 'llm-pulse' ), '<input type="text" name="org_address[street]" class="regular-text" value="' . esc_attr( $v( $a, 'street' ) ) . '" />' );
				View::field( __( 'City', 'llm-pulse' ), '<input type="text" name="org_address[locality]" class="regular-text" value="' . esc_attr( $v( $a, 'locality' ) ) . '" />' );
				View::field( __( 'Region', 'llm-pulse' ), '<input type="text" name="org_address[region]" class="regular-text" value="' . esc_attr( $v( $a, 'region' ) ) . '" />' );
				View::field( __( 'Postal code', 'llm-pulse' ), '<input type="text" name="org_address[postal]" class="small-text" value="' . esc_attr( $v( $a, 'postal' ) ) . '" />' );
				View::field( __( 'Country code', 'llm-pulse' ), '<input type="text" name="org_address[country]" class="small-text" maxlength="2" value="' . esc_attr( $v( $a, 'country' ) ) . '" placeholder="ES" />' );
				View::field( __( 'Latitude, longitude', 'llm-pulse' ), '<input type="text" name="org_geo[lat]" class="small-text" value="' . esc_attr( $v( $g, 'lat' ) ) . '" aria-label="' . esc_attr__( 'Latitude', 'llm-pulse' ) . '" /> <input type="text" name="org_geo[lng]" class="small-text" value="' . esc_attr( $v( $g, 'lng' ) ) . '" aria-label="' . esc_attr__( 'Longitude', 'llm-pulse' ) . '" />' );
				View::field( __( 'Opening hours (one line each)', 'llm-pulse' ), '<textarea name="org_hours" rows="3" class="regular-text code" placeholder="Mo-Fr 09:00-18:00&#10;Sa 10:00-14:00">' . esc_textarea( $o['org_hours'] ) . '</textarea>' );
				View::field( __( 'Price range', 'llm-pulse' ), '<input type="text" name="org_price_range" class="small-text" value="' . esc_attr( $o['org_price_range'] ) . '" placeholder="€€" />' );
				echo '</fieldset>';
				$auto = get_option( 'llmpulse_same_as', array() );
				/* translators: %s: URLs. */
				View::field( __( 'Profiles of the brand (sameAs, one per line)', 'llm-pulse' ), '<textarea name="same_as" rows="4" class="large-text code">' . esc_textarea( implode( "\n", (array) $o['same_as'] ) ) . '</textarea>', $auto ? sprintf( __( 'Also included from your LLM Pulse owned media: %s', 'llm-pulse' ), implode( ', ', (array) $auto ) ) : __( 'Your owned media profiles in LLM Pulse are added automatically when the site is connected.', 'llm-pulse' ) );
				echo '<h3>' . esc_html__( 'Pages', 'llm-pulse' ) . '</h3>';
				$types = array(
					'BlogPosting' => 'BlogPosting',
					'Article'     => 'Article',
					'NewsArticle' => 'NewsArticle',
					'TechArticle' => 'TechArticle',
					'WebPage'     => 'WebPage',
					'none'        => __( 'None (WebPage only)', 'llm-pulse' ),
				);
				$map   = (array) $o['type_schema'];
				foreach ( EditorPanel::post_types() as $pt ) {
					$obj = get_post_type_object( $pt );
					if ( ! $obj || 'product' === $pt ) {
						continue;
					}
					View::field( $obj->labels->name, View::select( 'type_schema[' . $pt . ']', $types, isset( $map[ $pt ] ) ? $map[ $pt ] : 'WebPage' ) );
				}
				echo '<p><label><input type="checkbox" name="faq_schema" value="1"' . checked( ! empty( $o['faq_schema'] ), true, false ) . ' /> ' . esc_html__( 'Mark up FAQ sections (as GEO Writer writes them) and details blocks as FAQPage', 'llm-pulse' ) . '</label></p>';
				echo '<p class="description">' . esc_html__( 'Products keep the structured data WooCommerce prints.', 'llm-pulse' ) . '</p>';
				View::form_end( __( 'Save', 'llm-pulse' ) );
			}
		);
		$this->section(
			__( 'Custom structured data for the whole site', 'llm-pulse' ),
			static function () use ( $o ) {
				echo '<p>' . esc_html__( 'JSON-LD added to every page, next to what your SEO plugin prints. Each page can also have its own in the editor. Saving turns on "Custom structured data".', 'llm-pulse' ) . '</p>';
				View::form_start( 'seo_schema', array( 'id' => 'llmpulse-seo-custom-schema' ) );
				echo '<input type="hidden" name="part" value="custom" />';
				echo '<p><select class="llmpulse-schema-template" data-target="llmpulse-custom-schema" aria-label="' . esc_attr__( 'Insert a template…', 'llm-pulse' ) . '"><option value="">' . esc_html__( 'Insert a template…', 'llm-pulse' ) . '</option>';
				foreach ( CustomSchema::templates() as $key => $json ) {
					echo '<option value="' . esc_attr( $json ) . '">' . esc_html( $key ) . '</option>';
				}
				echo '</select></p>';
				echo '<textarea id="llmpulse-custom-schema" name="custom_schema" rows="12" class="large-text code llmpulse-code" spellcheck="false">' . esc_textarea( $o['custom_schema'] ) . '</textarea>';
				echo '<p class="description">' . esc_html__( 'Variables: {{site_name}}, {{site_url}}, {{logo}}, {{org_id}}, and on single pages {{title}}, {{url}}, {{description}}, {{image}}, {{date_published}}, {{date_modified}}, {{author}}.', 'llm-pulse' ) . '</p>';
				View::form_end( __( 'Save', 'llm-pulse' ) );
				echo '<p>';
				$first = true;
				foreach ( CustomSchema::test_links( home_url( '/' ) ) as $label => $url ) {
					if ( ! $first ) {
						echo ' · ';
					}
					$first = false;
					View::render_external( $url, $label );
				}
				echo '</p>';
			}
		);
	}

	/**
	 * llms.txt (shared with Technical GEO).
	 */
	private function tab_llms() {
		$owner = Compat::llms_txt_owner();
		if ( $owner ) {
			/* translators: %s: plugin name. */
			echo '<div class="llmpulse-error llmpulse-error--warning"><p>' . esc_html( sprintf( __( '%s serves llms.txt on this site, so LLM Pulse leaves it alone. Turn that option off there to use the LLM Pulse version, written from a crawl of your site.', 'llm-pulse' ), $owner ) ) . '</p></div>';
		}
		( new TechnicalGeo() )->llms_panel();
	}

	/**
	 * robots.txt editor, tester and AI crawler rules.
	 */
	private function tab_robots() {
		$o     = Toolkit::options();
		$agent = $this->arg( 'agent', 'Googlebot' );
		$path  = $this->arg( 'path', '/' );
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			'robots.txt',
			static function () use ( $o ) {
				self::owner_notice( 'robots_txt' );
				if ( RobotsTxt::physical_file() ) {
					echo '<div class="llmpulse-error llmpulse-error--warning"><p>' . esc_html__( 'A static robots.txt file is in the WordPress folder. Crawlers get that file, and nothing set in WordPress (here or in any plugin) reaches them. Delete or rename it to use this editor.', 'llm-pulse' ) . '</p></div>';
				}
				View::form_start( 'seo_robots_txt', array( 'id' => 'llmpulse-robots-txt' ) );
				$body = '' !== trim( (string) $o['robots_txt'] ) ? (string) $o['robots_txt'] : RobotsTxt::default_body();
				echo '<textarea name="robots_txt" rows="12" class="large-text code llmpulse-code" spellcheck="false" aria-label="robots.txt">' . esc_textarea( $body ) . '</textarea>';
				echo '<p class="description">' . esc_html__( 'Your rules replace the WordPress default. The sitemap line is added when missing, and the AI crawler rules are appended below.', 'llm-pulse' ) . '</p>';
				View::form_end( __( 'Save robots.txt', 'llm-pulse' ) );
				$effective = RobotsTxt::effective();
				foreach ( RobotsTxt::lint( $effective ) as $w ) {
					echo '<div class="llmpulse-error llmpulse-error--warning"><p>' . esc_html( $w ) . '</p></div>';
				}
				echo '<h3>' . esc_html__( 'What crawlers receive now', 'llm-pulse' ) . '</h3><pre class="llmpulse-code" id="llmpulse-robots-effective">' . esc_html( $effective ) . '</pre>';
				echo '<p><a href="' . esc_url( home_url( '/robots.txt' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'View robots.txt', 'llm-pulse' ) . '</a></p>';
			}
		);
		$this->section(
			__( 'Test a URL', 'llm-pulse' ),
			static function () use ( $agent, $path ) {
				$agents = array( 'Googlebot', 'Bingbot', 'GPTBot', 'OAI-SearchBot', 'ChatGPT-User', 'ClaudeBot', 'Claude-User', 'PerplexityBot', 'Google-Extended', 'Applebot-Extended', 'CCBot', 'Bytespider', 'meta-externalagent', '*' );
				foreach ( Bots::crawlers() as $bot ) {
					$agents[] = $bot[4];
				}
				$agents = array_values( array_unique( array_filter( $agents ) ) );
				echo '<form method="get" class="llmpulse-toolbar"><input type="hidden" name="page" value="llmpulse-seo" /><input type="hidden" name="tab" value="robots" />';
				View::render_select( 'agent', array_combine( $agents, $agents ), $agent, array( 'aria-label' => __( 'Crawler', 'llm-pulse' ) ) );
				echo ' <input type="text" name="path" class="regular-text" value="' . esc_attr( $path ) . '" aria-label="' . esc_attr__( 'Path or URL', 'llm-pulse' ) . '" /> <button class="button">' . esc_html__( 'Test', 'llm-pulse' ) . '</button></form>';
				if ( preg_match( '#^https?://#i', $path ) ) {
					$query     = (string) wp_parse_url( $path, PHP_URL_QUERY );
					$test_path = (string) wp_parse_url( $path, PHP_URL_PATH ) . ( '' !== $query ? '?' . $query : '' );
				} else {
					$test_path = '/' . ltrim( $path, '/' );
				}
				$result = RobotsTxt::test( RobotsTxt::effective(), $agent, $test_path );
				echo '<p id="llmpulse-robots-result">';
				if ( $result['allowed'] ) {
					View::render_badge( __( 'Allowed', 'llm-pulse' ), 'good' );
				} else {
					View::render_badge( __( 'Blocked', 'llm-pulse' ), 'bad' );
				}
				if ( $result['rule'] ) {
					/* translators: 1: rule, 2: user agent group. */
					echo ' ' . esc_html( sprintf( __( 'Rule: %1$s (group "%2$s")', 'llm-pulse' ), $result['rule'], $result['group'] ) );
				} else {
					echo ' ' . esc_html__( 'No rule matches: allowed by default.', 'llm-pulse' );
				}
				echo '</p>';
			}
		);
		echo '</div>';
		( new TechnicalGeo() )->robots_panel();
	}

	/**
	 * Redirects and the 404 monitor.
	 */
	private function tab_redirects() {
		$owner = Compat::owner( 'redirects' );
		if ( $owner ) {
			/* translators: %s: plugin name. */
			echo '<div class="llmpulse-error llmpulse-error--info"><p>' . esc_html( sprintf( __( '%s manages redirects on your site, so LLM Pulse does not. You can import its redirects in the Import tab if you switch.', 'llm-pulse' ), $owner ) ) . '</p></div>';
			return;
		}
		if ( ! Toolkit::wanted( 'redirects' ) ) {
			$on = array_keys( array_filter( (array) Toolkit::options()['enabled'] ) );
			View::empty_state( __( 'Turn on "Redirects and 404 monitor" to manage redirects and see which missing pages people and AI crawlers ask for.', 'llm-pulse' ), View::action_form( 'seo_features', array( 'features' => array_merge( $on, array( 'redirects' ) ) ), __( 'Turn on', 'llm-pulse' ), array( 'class' => 'button button-primary' ) ) );
			return;
		}
		$o      = Toolkit::options();
		$search = $this->arg( 's' );
		$paged  = $this->paged();
		$list   = Redirects::rules( $paged, 25, $search );
		$labels = self::code_labels();
		$this->section(
			__( 'Add a redirect', 'llm-pulse' ),
			static function () use ( $labels ) {
				View::form_start(
					'seo_redirect_save',
					array(
						'id'    => 'llmpulse-redirect-add',
						'class' => 'llmpulse-inline-fields',
					)
				);
				echo '<input type="text" name="source" class="regular-text" placeholder="/old-page" required aria-label="' . esc_attr__( 'From', 'llm-pulse' ) . '" /> ';
				View::render_select(
					'match_type',
					array(
						'exact'  => __( 'Exact path', 'llm-pulse' ),
						'prefix' => __( 'Path and everything under it', 'llm-pulse' ),
						'regex'  => __( 'Pattern (regular expression)', 'llm-pulse' ),
					),
					'exact',
					array( 'aria-label' => __( 'Match', 'llm-pulse' ) )
				);
				echo ' <input type="text" name="target" class="regular-text" placeholder="/new-page" aria-label="' . esc_attr__( 'To', 'llm-pulse' ) . '" /> ';
				View::render_select( 'code', $labels, '301', array( 'aria-label' => __( 'Type', 'llm-pulse' ) ) );
				View::form_end( __( 'Add', 'llm-pulse' ) );
				echo '<p class="description">' . esc_html__( 'Prefix: "/old-blog" also redirects "/old-blog/any/post"; put * in the target to keep the rest of the path. Pattern: "^/p/(\d+)$" to "/posts/$1".', 'llm-pulse' ) . '</p>';
			}
		);
		$base = $this->base_url( array( 'tab' => 'redirects' ), false );
		$this->section(
			__( 'Redirects', 'llm-pulse' ),
			static function () use ( $list, $search, $paged, $base, $labels ) {
				echo '<form method="get" class="llmpulse-toolbar"><input type="hidden" name="page" value="llmpulse-seo" /><input type="hidden" name="tab" value="redirects" /><input type="search" name="s" value="' . esc_attr( $search ) . '" aria-label="' . esc_attr__( 'Search', 'llm-pulse' ) . '" /> <button class="button">' . esc_html__( 'Search', 'llm-pulse' ) . '</button></form>';
				View::table(
					array(
						'source'   => array(
							'label'  => __( 'From', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$badge = 'exact' !== $r['match_type'] ? ' ' . View::badge( 'prefix' === $r['match_type'] ? __( 'Prefix', 'llm-pulse' ) : __( 'Pattern', 'llm-pulse' ), 'info' ) : '';
								return '<code>' . esc_html( $r['source'] ) . '</code>' . $badge . ( $r['note'] ? '<br><small>' . esc_html( $r['note'] ) . '</small>' : '' );
							},
						),
						'target'   => array(
							'label'  => __( 'To', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return $r['target'] ? '<code>' . esc_html( $r['target'] ) . '</code>' : '–';
							},
						),
						'code'     => array(
							'label'  => __( 'Type', 'llm-pulse' ),
							'render' => static function ( $r ) use ( $labels ) {
								return esc_html( isset( $labels[ $r['code'] ] ) ? $labels[ $r['code'] ] : $r['code'] );
							},
						),
						'hits'     => array(
							'label'   => __( 'Hits', 'llm-pulse' ),
							'numeric' => true,
						),
						'last_hit' => array(
							'label'  => __( 'Last used', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( $r['last_hit'] ? Format::ago( $r['last_hit'] . ' UTC' ) : '–' );
							},
						),
						'actions'  => array(
							'label'  => '',
							'render' => static function ( $r ) {
								return View::action_form(
									'seo_redirect_delete',
									array( 'ids' => array( $r['id'] ) ),
									__( 'Delete', 'llm-pulse' ),
									array(
										'class'   => 'button-link button-link-delete',
										'inline'  => true,
										'confirm' => __( 'Delete this redirect?', 'llm-pulse' ),
									)
								);
							},
						),
					),
					$list['rows'],
					array( 'empty' => __( 'No redirects yet.', 'llm-pulse' ) )
				);
				View::pagination( $paged, 25, $list['total'], $base );
			}
		);
		$bots_only = (bool) $this->arg( 'bots' );
		$page_404  = max( 1, (int) $this->arg( 'p404', 1 ) );
		$missing   = Redirects::not_found( $page_404, 25, $bots_only );
		$this->section(
			__( 'Pages not found', 'llm-pulse' ),
			static function () use ( $missing, $bots_only, $page_404 ) {
				echo '<p>' . esc_html__( 'Missing pages people, search engines and AI crawlers asked for. Redirect the ones that matter to the closest live page.', 'llm-pulse' ) . '</p>';
				echo '<p class="llmpulse-toolbar"><a class="button' . ( $bots_only ? '' : ' button-primary' ) . '" href="' . esc_url( View::page_url( 'seo', array( 'tab' => 'redirects' ) ) ) . '">' . esc_html__( 'All', 'llm-pulse' ) . '</a> <a class="button' . ( $bots_only ? ' button-primary' : '' ) . '" href="' . esc_url( View::page_url( 'seo', array( 'tab' => 'redirects', 'bots' => 1 ) ) ) . '">' . esc_html__( 'Asked for by AI crawlers', 'llm-pulse' ) . '</a></p>';
				View::table(
					array(
						'path'      => array(
							'label'  => __( 'Path', 'llm-pulse' ),
							'render' => static function ( $r ) {
								/* translators: %s: host. */
								$from = $r['referrer_host'] ? '<br><small>' . esc_html( sprintf( __( 'Linked from %s', 'llm-pulse' ), $r['referrer_host'] ) ) . '</small>' : '';
								return '<code>' . esc_html( $r['path'] ) . '</code>' . $from;
							},
						),
						'hits'      => array(
							'label'   => __( 'Hits', 'llm-pulse' ),
							'numeric' => true,
						),
						'bot_hits'  => array(
							'label'  => __( 'AI crawlers', 'llm-pulse' ),
							'render' => static function ( $r ) {
								if ( ! (int) $r['bot_hits'] ) {
									return '–';
								}
								$bots = Bots::crawlers();
								$name = isset( $bots[ $r['last_bot'] ] ) ? $bots[ $r['last_bot'] ][0] : $r['last_bot'];
								return View::badge( number_format_i18n( (int) $r['bot_hits'] ) . ' · ' . $name, 'info' );
							},
						),
						'last_seen' => array(
							'label'  => __( 'Last seen', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( Format::ago( $r['last_seen'] . ' UTC' ) );
							},
						),
						'fix'       => array(
							'label'  => __( 'Redirect to', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return View::action_form(
									'seo_404_redirect',
									array( 'id' => $r['id'] ),
									__( 'Redirect', 'llm-pulse' ),
									array(
										'inline' => true,
										'inner'  => '<input type="text" name="target" class="regular-text" placeholder="/" required aria-label="' . esc_attr__( 'To', 'llm-pulse' ) . '" /> ',
									)
								) . ' ' . View::action_form(
									'seo_404_clear',
									array( 'ids' => array( $r['id'] ) ),
									__( 'Ignore', 'llm-pulse' ),
									array(
										'class'  => 'button-link',
										'inline' => true,
									)
								);
							},
						),
					),
					$missing['rows'],
					array( 'empty' => __( 'No missing pages recorded.', 'llm-pulse' ) )
				);
				if ( $missing['total'] > 25 ) {
					View::pagination( $page_404, 25, $missing['total'], View::page_url( 'seo', array( 'tab' => 'redirects', 'bots' => $bots_only ? 1 : '' ) ) );
				}
				if ( $missing['rows'] ) {
					View::render_action_form(
						'seo_404_clear',
						array(),
						__( 'Clear the list', 'llm-pulse' ),
						array(
							'class'   => 'button-link button-link-delete',
							'confirm' => __( 'Clear every recorded missing page?', 'llm-pulse' ),
						)
					);
				}
			}
		);
		echo '<div class="llmpulse-grid llmpulse-grid--2">';
		$this->section(
			__( 'Options', 'llm-pulse' ),
			static function () use ( $o ) {
				View::form_start( 'seo_redirect_opts', array( 'id' => 'llmpulse-redirect-opts' ) );
				echo '<p><label><input type="checkbox" name="redirect_slugs" value="1"' . checked( ! empty( $o['redirect_slugs'] ), true, false ) . ' /> ' . esc_html__( 'Add a 301 when the permalink of a published page changes', 'llm-pulse' ) . '</label></p>';
				echo '<p><label><input type="checkbox" name="log_404" value="1"' . checked( ! empty( $o['log_404'] ), true, false ) . ' /> ' . esc_html__( 'Record pages not found (path, hits and referring site; no IP address)', 'llm-pulse' ) . '</label></p>';
				View::form_end( __( 'Save', 'llm-pulse' ), 'button' );
			}
		);
		$this->section(
			__( 'Import and export', 'llm-pulse' ),
			static function () {
				View::render_action_form( 'seo_redirect_export', array(), __( 'Download as CSV', 'llm-pulse' ) );
				View::form_start( 'seo_redirect_csv', array( 'id' => 'llmpulse-redirect-csv' ) );
				echo '<textarea name="csv" rows="4" class="large-text code" placeholder="/old-page,/new-page,301,exact" aria-label="CSV"></textarea>';
				View::form_end( __( 'Import CSV lines', 'llm-pulse' ), 'button' );
			}
		);
		echo '</div>';
	}

	/**
	 * Redirect type labels.
	 *
	 * @return array
	 */
	private static function code_labels() {
		return array(
			'301' => __( '301 Moved permanently', 'llm-pulse' ),
			'302' => __( '302 Found (temporary)', 'llm-pulse' ),
			'307' => __( '307 Temporary redirect', 'llm-pulse' ),
			'308' => __( '308 Permanent redirect', 'llm-pulse' ),
			'410' => __( '410 Gone (no target)', 'llm-pulse' ),
			'451' => __( '451 Unavailable for legal reasons', 'llm-pulse' ),
		);
	}

	/**
	 * Bulk editor of titles and descriptions.
	 */
	private function tab_bulk() {
		$target = PostFields::write_target();
		$types  = array();
		foreach ( EditorPanel::post_types() as $pt ) {
			$obj = get_post_type_object( $pt );
			if ( $obj ) {
				$types[ $pt ] = $obj->labels->name;
			}
		}
		$type    = sanitize_key( $this->arg( 'type', 'post' ) );
		$type    = isset( $types[ $type ] ) ? $type : (string) key( $types );
		$missing = (bool) $this->arg( 'missing' );
		$paged   = $this->paged();
		$base    = $this->base_url(
			array(
				'tab'     => 'bulk',
				'type'    => $type,
				'missing' => $missing ? 1 : '',
			),
			false
		);
		$this->section(
			__( 'Titles and descriptions of all your pages', 'llm-pulse' ),
			static function () use ( $target, $types, $type, $missing, $paged, $base ) {
				if ( '' === $target['title'] ) {
					/* translators: %s: plugin name. */
					echo '<div class="llmpulse-error llmpulse-error--info"><p>' . esc_html( sprintf( __( '%s keeps its titles in its own tables. Edit them there.', 'llm-pulse' ), $target['owner'] ) ) . '</p></div>';
					return;
				}
				if ( $target['owner'] ) {
					/* translators: %s: plugin name. */
					echo '<div class="llmpulse-error llmpulse-error--info"><p>' . esc_html( sprintf( __( 'Saved in the %s fields, since it handles your SEO: nothing is duplicated.', 'llm-pulse' ), $target['owner'] ) ) . '</p></div>';
				} elseif ( ! Toolkit::active( 'meta' ) ) {
					self::owner_notice( 'meta' );
				}
				echo '<form method="get" class="llmpulse-toolbar"><input type="hidden" name="page" value="llmpulse-seo" /><input type="hidden" name="tab" value="bulk" />';
				View::render_select( 'type', $types, $type, array( 'aria-label' => __( 'Content type', 'llm-pulse' ) ) );
				echo ' <label><input type="checkbox" name="missing" value="1"' . checked( $missing, true, false ) . ' /> ' . esc_html__( 'Only without a description', 'llm-pulse' ) . '</label> <button class="button">' . esc_html__( 'Filter', 'llm-pulse' ) . '</button></form>';
				$args = array(
					'post_type'      => $type,
					'post_status'    => 'publish',
					'posts_per_page' => 20,
					'paged'          => $paged,
				);
				if ( $missing ) {
					$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin screen.
						'relation' => 'OR',
						array(
							'key'     => $target['description'],
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'   => $target['description'],
							'value' => '',
						),
					);
				}
				$query    = new \WP_Query( $args );
				$template = (string) Toolkit::options()['title_template'];
				if ( ! $query->posts ) {
					View::empty_state( __( 'Nothing to edit here.', 'llm-pulse' ) );
					return;
				}
				View::form_start( 'seo_bulk', array( 'id' => 'llmpulse-seo-bulk' ) );
				View::table(
					array(
						'page'  => array(
							'label'  => __( 'Page', 'llm-pulse' ),
							'render' => static function ( $p ) {
								$link = (string) get_permalink( $p );
								return '<a href="' . esc_url( (string) get_edit_post_link( $p->ID ) ) . '"><strong>' . esc_html( get_the_title( $p ) ) . '</strong></a><br><small><a href="' . esc_url( $link ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( (string) wp_parse_url( $link, PHP_URL_PATH ) ) . '</a></small>';
							},
						),
						'title' => array(
							'label'  => __( 'SEO title', 'llm-pulse' ),
							'render' => static function ( $p ) use ( $target, $template ) {
								return '<input type="text" class="large-text" data-llmpulse-count="60" name="seo[' . (int) $p->ID . '][title]" value="' . esc_attr( (string) get_post_meta( $p->ID, $target['title'], true ) ) . '" placeholder="' . esc_attr( Meta::render( $template, wp_strip_all_tags( get_the_title( $p ) ) ) ) . '" aria-label="' . esc_attr__( 'SEO title', 'llm-pulse' ) . '" />';
							},
						),
						'desc'  => array(
							'label'  => __( 'Meta description', 'llm-pulse' ),
							'render' => static function ( $p ) use ( $target ) {
								return '<textarea class="large-text" rows="2" data-llmpulse-count="158" name="seo[' . (int) $p->ID . '][description]" placeholder="' . esc_attr( PostFields::description( $p->ID ) ) . '" aria-label="' . esc_attr__( 'Meta description', 'llm-pulse' ) . '">' . esc_textarea( (string) get_post_meta( $p->ID, $target['description'], true ) ) . '</textarea>';
							},
						),
					),
					$query->posts
				);
				View::form_end( __( 'Save all', 'llm-pulse' ) );
				View::pagination( $paged, 20, (int) $query->found_posts, $base );
			}
		);
	}

	/**
	 * Images used without alt text.
	 */
	private function tab_images() {
		$paged = $this->paged();
		$base  = $this->base_url( array( 'tab' => 'images' ), false );
		$this->section(
			__( 'Images AI cannot read', 'llm-pulse' ),
			static function () use ( $paged, $base ) {
				echo '<p>' . esc_html__( 'AI assistants, search engines and screen readers rely on alt text to understand images. These images have none.', 'llm-pulse' ) . '</p>';
				$query = new \WP_Query(
					array(
						'post_type'      => 'attachment',
						'post_status'    => 'inherit',
						'post_mime_type' => 'image',
						'posts_per_page' => 20,
						'paged'          => $paged,
						'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin audit.
							'relation' => 'OR',
							array(
								'key'     => '_wp_attachment_image_alt',
								'compare' => 'NOT EXISTS',
							),
							array(
								'key'   => '_wp_attachment_image_alt',
								'value' => '',
							),
						),
					)
				);
				if ( ! $query->posts ) {
					View::empty_state( __( 'Every image has alt text.', 'llm-pulse' ) );
					return;
				}
				View::form_start( 'seo_alt', array( 'id' => 'llmpulse-alt-audit' ) );
				View::table(
					array(
						'img'  => array(
							'label'  => '',
							'render' => static function ( $p ) {
								return wp_get_attachment_image( $p->ID, array( 64, 64 ) );
							},
						),
						'file' => array(
							'label'  => __( 'Image', 'llm-pulse' ),
							'render' => static function ( $p ) {
								$parent = $p->post_parent ? '<br><small>' . esc_html( get_the_title( $p->post_parent ) ) . '</small>' : '';
								return esc_html( wp_basename( (string) get_attached_file( $p->ID ) ) ) . $parent;
							},
						),
						'alt'  => array(
							'label'  => __( 'Alt text', 'llm-pulse' ),
							'render' => static function ( $p ) {
								return '<input type="text" class="large-text" name="alt[' . (int) $p->ID . ']" value="" placeholder="' . esc_attr( wp_strip_all_tags( $p->post_title ) ) . '" aria-label="' . esc_attr__( 'Alt text', 'llm-pulse' ) . '" />';
							},
						),
					),
					$query->posts
				);
				View::form_end( __( 'Save alt texts', 'llm-pulse' ) );
				View::pagination( $paged, 20, (int) $query->found_posts, $base );
			}
		);
	}

	/**
	 * Importer.
	 */
	private function tab_import() {
		$sources = Import::sources();
		$this->section(
			__( 'Bring your SEO data with you', 'llm-pulse' ),
			static function () use ( $sources ) {
				echo '<p>' . esc_html__( 'Copies titles, descriptions, noindex, canonical and share images of every page, site settings and redirects into LLM Pulse. Only empty fields are filled unless you choose to overwrite, and the other plugin\'s data is never changed or deleted.', 'llm-pulse' ) . '</p>';
				if ( ! $sources ) {
					View::empty_state( __( 'No data from Yoast SEO, Rank Math, All in One SEO, SEOPress, The SEO Framework or Redirection was found.', 'llm-pulse' ) );
					return;
				}
				foreach ( $sources as $key => $s ) {
					echo '<div class="llmpulse-import-source" data-source="' . esc_attr( $key ) . '"><h3>' . esc_html( $s['name'] );
					if ( $s['active'] ) {
						echo ' ';
						View::render_badge( __( 'Active', 'llm-pulse' ), 'info' );
					}
					echo '</h3>';
					if ( $s['active'] ) {
						echo '<p class="description">' . esc_html__( 'While it is active it keeps handling your SEO; importing prepares LLM Pulse for when you switch.', 'llm-pulse' ) . '</p>';
					}
					View::render_action_form(
						'seo_import',
						array( 'source' => $key ),
						__( 'Import', 'llm-pulse' ),
						array(
							'class' => 'button button-primary',
							'inner' => static function () use ( $s ) {
								if ( $s['posts'] ) {
									/* translators: %d: number of pages. */
									echo '<label><input type="checkbox" name="what[]" value="posts" checked /> ' . esc_html( sprintf( _n( 'SEO fields of %d page', 'SEO fields of %d pages', $s['posts'], 'llm-pulse' ), $s['posts'] ) ) . '</label><br>';
								}
								if ( $s['settings'] ) {
									echo '<label><input type="checkbox" name="what[]" value="settings" checked /> ' . esc_html__( 'Site settings (separator, home, organization, profiles, verification codes)', 'llm-pulse' ) . '</label><br>';
								}
								if ( $s['redirects'] ) {
									/* translators: %d: number of redirects. */
									echo '<label><input type="checkbox" name="what[]" value="redirects" checked /> ' . esc_html( sprintf( _n( '%d redirect', '%d redirects', $s['redirects'], 'llm-pulse' ), $s['redirects'] ) ) . '</label><br>';
								}
								echo '<label><input type="checkbox" name="overwrite" value="1" /> ' . esc_html__( 'Overwrite values already set in LLM Pulse', 'llm-pulse' ) . '</label><br><br>';
							},
						)
					);
					echo '</div>';
				}
			}
		);
	}

	/**
	 * Head inspector.
	 */
	private function tab_inspect() {
		$url = $this->arg( 'url', home_url( '/' ) );
		$this->section(
			__( 'What search engines and AI read in the head of a page', 'llm-pulse' ),
			static function () use ( $url ) {
				echo '<form method="get" class="llmpulse-toolbar"><input type="hidden" name="page" value="llmpulse-seo" /><input type="hidden" name="tab" value="inspect" /><input type="url" name="url" class="large-text" value="' . esc_attr( $url ) . '" aria-label="URL" /> <button class="button">' . esc_html__( 'Inspect', 'llm-pulse' ) . '</button></form>';
				if ( ! Url::is_own( $url ) ) {
					View::empty_state( __( 'Enter a URL of this site.', 'llm-pulse' ) );
					return;
				}
				// TLS verification is off for this request to the site itself (core's loopback
				// filter), so redirects are followed one hop at a time and never off the site.
				$target = $url;
				for ( $hop = 0; $hop <= 3; $hop++ ) {
					$res      = wp_safe_remote_get(
						$target,
						array(
							'timeout'     => 15,
							'redirection' => 0,
							'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
						)
					);
					$code     = (int) wp_remote_retrieve_response_code( $res );
					$location = (string) wp_remote_retrieve_header( $res, 'location' );
					if ( $code < 300 || $code > 399 || '' === $location ) {
						break;
					}
					$target = \WP_Http::make_absolute_url( $location, $target );
					if ( ! Url::is_own( $target ) ) {
						View::empty_state( __( 'Enter a URL of this site.', 'llm-pulse' ) );
						return;
					}
				}
				if ( is_wp_error( $res ) ) {
					$res = wp_remote_get( $url, array( 'timeout' => 15, 'redirection' => 0 ) ); // Own site on a local address (blocked by the safe variant).
				}
				if ( is_wp_error( $res ) ) {
					echo '<div class="llmpulse-error"><p>' . esc_html( $res->get_error_message() ) . '</p></div>';
					return;
				}
				$report = self::analyze_head( (string) wp_remote_retrieve_body( $res ) );
				echo '<div id="llmpulse-inspect-report">';
				foreach ( $report['problems'] as $problem ) {
					echo '<div class="llmpulse-error llmpulse-error--warning"><p>' . esc_html( $problem ) . '</p></div>';
				}
				if ( ! $report['problems'] ) {
					echo '<p>';
					View::render_badge( __( 'No duplicate or missing tags', 'llm-pulse' ), 'good' );
					echo '</p>';
				}
				View::table(
					array(
						'tag'   => array(
							'label'  => __( 'Tag', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return '<code>' . esc_html( $r[0] ) . '</code>';
							},
						),
						'value' => array(
							'label'  => __( 'Value', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( Format::excerpt( $r[1], 160 ) );
							},
						),
					),
					$report['tags']
				);
				if ( $report['schema'] ) {
					/* translators: %s: schema types. */
					echo '<p>' . esc_html( sprintf( __( 'Structured data types: %s', 'llm-pulse' ), implode( ', ', $report['schema'] ) ) ) . '</p>';
				}
				echo '<p>';
				$first = true;
				foreach ( CustomSchema::test_links( $url ) as $label => $link ) {
					if ( ! $first ) {
						echo ' · ';
					}
					$first = false;
					View::render_external( $link, $label );
				}
				echo '</p></div>';
			}
		);
	}

	/**
	 * Parses the head of an HTML page.
	 *
	 * @param string $html HTML.
	 * @return array { tags: [[name, value]], schema: string[], problems: string[] }
	 */
	public static function analyze_head( $html ) {
		$tags   = array();
		$counts = array();
		$schema = array();
		$head   = preg_match( '#<head[^>]*>(.*?)</head>#is', $html, $hm ) ? $hm[1] : $html;
		if ( preg_match( '#<title[^>]*>(.*?)</title>#is', $head, $m ) ) {
			$tags[] = array( 'title', html_entity_decode( trim( wp_strip_all_tags( $m[1] ) ), ENT_QUOTES ) );
		}
		$counts['title'] = preg_match_all( '#<title[^>]*>#i', $head );
		if ( preg_match_all( '#<meta\s[^>]*>#i', $head, $all ) ) {
			foreach ( $all[0] as $tag ) {
				if ( ! preg_match( '#\b(?:name|property)=["\']([^"\']+)["\']#i', $tag, $n ) || ! preg_match( '#\bcontent=["\']([^"\']*)["\']#i', $tag, $c ) ) {
					continue;
				}
				$name = strtolower( $n[1] );
				if ( in_array( $name, array( 'description', 'robots', 'og:title', 'og:description', 'og:image', 'og:url', 'og:type', 'twitter:card', 'twitter:title', 'google-site-verification', 'msvalidate.01' ), true ) ) {
					$tags[]          = array( $name, html_entity_decode( $c[1], ENT_QUOTES ) );
					$counts[ $name ] = ( isset( $counts[ $name ] ) ? $counts[ $name ] : 0 ) + 1;
				}
			}
		}
		if ( preg_match_all( '#<link\s[^>]*rel=["\']canonical["\'][^>]*>#i', $head, $mm ) ) {
			foreach ( $mm[0] as $tag ) {
				if ( preg_match( '#href=["\']([^"\']+)["\']#i', $tag, $h ) ) {
					$tags[] = array( 'canonical', $h[1] );
				}
			}
			$counts['canonical'] = count( $mm[0] );
		}
		if ( preg_match_all( '#<script[^>]*application/ld\+json[^>]*>(.*?)</script>#is', $html, $mm ) ) {
			foreach ( $mm[1] as $json ) {
				$data  = json_decode( trim( $json ), true );
				$items = isset( $data['@graph'] ) ? $data['@graph'] : ( isset( $data[0] ) ? $data : array( $data ) );
				foreach ( (array) $items as $item ) {
					if ( is_array( $item ) && isset( $item['@type'] ) ) {
						foreach ( (array) $item['@type'] as $t ) {
							$schema[] = (string) $t;
						}
					}
				}
			}
		}
		$problems = array();
		foreach ( $counts as $name => $n ) {
			if ( $n > 1 ) {
				/* translators: 1: tag, 2: count. */
				$problems[] = sprintf( _n( '"%1$s" appears %2$d time: two plugins or the theme print it.', '"%1$s" appears %2$d times: two plugins or the theme print it.', $n, 'llm-pulse' ), $name, $n );
			}
		}
		if ( empty( $counts['description'] ) ) {
			$problems[] = __( 'No meta description.', 'llm-pulse' );
		}
		if ( empty( $counts['canonical'] ) ) {
			$problems[] = __( 'No canonical URL.', 'llm-pulse' );
		}
		$dupes = array_diff_assoc( $schema, array_unique( $schema ) );
		foreach ( array_unique( $dupes ) as $type ) {
			if ( in_array( $type, array( 'Organization', 'WebSite', 'WebPage', 'BreadcrumbList', 'FAQPage', 'Article', 'BlogPosting' ), true ) ) {
				/* translators: %s: schema type. */
				$problems[] = sprintf( __( 'Structured data "%s" is output more than once.', 'llm-pulse' ), $type );
			}
		}
		return array(
			'tags'     => $tags,
			'schema'   => array_values( array_unique( $schema ) ),
			'problems' => $problems,
		);
	}

	/**
	 * Saves feature toggles (refusing those another plugin covers).
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function save_features( array $post ) {
		$chosen  = isset( $post['features'] ) ? array_map( 'sanitize_key', (array) $post['features'] ) : array();
		$current = (array) Toolkit::options()['enabled'];
		$enabled = array();
		foreach ( array_keys( Toolkit::features() ) as $key ) {
			// A feature another plugin covers cannot be turned on here, and its checkbox
			// is disabled (never submitted): keep its stored choice for when that plugin goes.
			$enabled[ $key ] = 'augment' === $key || '' === Compat::owner( $key ) ? in_array( $key, $chosen, true ) : ! empty( $current[ $key ] );
		}
		$values = array( 'enabled' => $enabled );
		if ( isset( $post['_llmpulse_back'] ) ) {
			// The full form (not a one-click "Turn on" button) also carries this checkbox.
			$values['keep_on_uninstall'] = ! empty( $post['keep_on_uninstall'] );
		}
		Toolkit::save( $values );
		if ( ! empty( $enabled['schema'] ) || ! empty( $enabled['augment'] ) ) {
			Toolkit::refresh_same_as();
		}
		if ( ! empty( $enabled['indexnow'] ) ) {
			IndexNow::key();
		}
		Notices::flash( 'success', __( 'SEO features saved.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Saves titles and indexing rules.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function save_titles( array $post ) {
		$template = Actions::text( $post, 'title_template' );
		$archive  = Actions::text( $post, 'archive_template' );
		$sep      = Actions::text( $post, 'separator' );
		$values   = array(
			'title_template'   => false !== strpos( $template, '%title%' ) ? $template : '%title% %sep% %site%',
			'archive_template' => false !== strpos( $archive, '%title%' ) ? $archive : '%title% %sep% %site%',
			'separator'        => '' !== $sep ? mb_substr( $sep, 0, 3 ) : '|',
			'home_title'       => Actions::text( $post, 'home_title' ),
			'home_description' => Actions::textarea( $post, 'home_description' ),
			'feed_after'       => Actions::text( $post, 'feed_after' ),
		);
		foreach ( array( 'noindex_date', 'noindex_author', 'noindex_tag', 'noindex_paged', 'noindex_empty_terms', 'redirect_attachment' ) as $key ) {
			$values[ $key ] = ! empty( $post[ $key ] );
		}
		Toolkit::save( $values );
		Notices::flash( 'success', __( 'Titles and meta settings saved.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Saves social or verification settings.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function save_social( array $post ) {
		if ( 'verification' === Actions::text( $post, 'part' ) ) {
			$codes = array();
			foreach ( array_keys( Verification::services() ) as $key ) {
				$code = isset( $post['verification'][ $key ] ) && is_scalar( $post['verification'][ $key ] ) ? Verification::clean( (string) $post['verification'][ $key ] ) : '';
				if ( '' !== $code ) {
					$codes[ $key ] = $code;
				}
			}
			Toolkit::save( array( 'verification' => $codes ) );
		} else {
			$handle = preg_replace( '/[^A-Za-z0-9_]/', '', Actions::text( $post, 'twitter_site' ) );
			Toolkit::save(
				array(
					'og_image'      => Actions::int( $post, 'og_image' ),
					'twitter_site'  => '' !== $handle ? '@' . $handle : '',
					'facebook_page' => esc_url_raw( Actions::text( $post, 'facebook_page' ) ),
				)
			);
		}
		Notices::flash( 'success', __( 'Saved.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Saves structured data settings.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function save_schema( array $post ) {
		if ( 'custom' === Actions::text( $post, 'part' ) ) {
			$json   = isset( $post['custom_schema'] ) && is_string( $post['custom_schema'] ) ? $post['custom_schema'] : '';
			$parsed = CustomSchema::parse( $json );
			if ( is_wp_error( $parsed ) ) {
				Notices::flash( 'error', $parsed->get_error_message() );
				return null;
			}
			$values = array( 'custom_schema' => CustomSchema::sanitize( $json ) );
			if ( '' !== trim( $json ) ) {
				$o                             = Toolkit::options();
				$o['enabled']['custom_schema'] = true;
				$values['enabled']             = $o['enabled'];
			}
			Toolkit::save( $values );
			Notices::flash( 'success', __( 'Custom structured data saved.', 'llm-pulse' ) );
			return null;
		}
		$type    = Actions::text( $post, 'org_type' );
		$address = array();
		foreach ( array( 'street', 'locality', 'region', 'postal', 'country' ) as $k ) {
			$address[ $k ] = isset( $post['org_address'][ $k ] ) && is_scalar( $post['org_address'][ $k ] ) ? sanitize_text_field( (string) $post['org_address'][ $k ] ) : '';
		}
		$address['country'] = strtoupper( substr( $address['country'], 0, 2 ) );
		$geo                = array();
		foreach ( array( 'lat', 'lng' ) as $k ) {
			$value     = isset( $post['org_geo'][ $k ] ) && is_scalar( $post['org_geo'][ $k ] ) ? str_replace( ',', '.', trim( (string) $post['org_geo'][ $k ] ) ) : '';
			$geo[ $k ] = is_numeric( $value ) ? (string) (float) $value : '';
		}
		$map = array();
		foreach ( isset( $post['type_schema'] ) && is_array( $post['type_schema'] ) ? $post['type_schema'] : array() as $pt => $t ) {
			if ( post_type_exists( sanitize_key( $pt ) ) && in_array( $t, array( 'BlogPosting', 'Article', 'NewsArticle', 'TechArticle', 'WebPage', 'none' ), true ) ) {
				$map[ sanitize_key( $pt ) ] = $t;
			}
		}
		Toolkit::save(
			array(
				'org_type'        => isset( Schema::org_types()[ $type ] ) ? $type : 'Organization',
				'org_name'        => Actions::text( $post, 'org_name' ),
				'org_logo'        => Actions::int( $post, 'org_logo' ),
				'org_description' => Actions::textarea( $post, 'org_description' ),
				'org_email'       => sanitize_email( Actions::text( $post, 'org_email' ) ),
				'org_phone'       => Actions::text( $post, 'org_phone' ),
				'org_address'     => array_filter( $address ),
				'org_geo'         => array_filter( $geo, 'strlen' ),
				'org_hours'       => Actions::textarea( $post, 'org_hours' ),
				'org_price_range' => Actions::text( $post, 'org_price_range' ),
				'same_as'         => array_values( array_filter( array_map( 'esc_url_raw', Actions::lines( $post, 'same_as' ) ) ) ),
				'type_schema'     => $map,
				'faq_schema'      => ! empty( $post['faq_schema'] ),
			)
		);
		Toolkit::refresh_same_as();
		Notices::flash( 'success', __( 'Structured data settings saved.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Saves robots.txt.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function save_robots_txt( array $post ) {
		$body = isset( $post['robots_txt'] ) && is_string( $post['robots_txt'] ) ? $post['robots_txt'] : '';
		$body = trim( str_replace( "\r\n", "\n", wp_strip_all_tags( wp_check_invalid_utf8( $body ) ) ) );
		$body = substr( $body, 0, 20000 );
		if ( trim( RobotsTxt::default_body() ) === $body ) {
			$body = '';
		}
		$values = array( 'robots_txt' => $body );
		if ( '' !== $body && '' === Compat::owner( 'robots_txt' ) ) {
			$o                          = Toolkit::options();
			$o['enabled']['robots_txt'] = true;
			$values['enabled']          = $o['enabled'];
		}
		Toolkit::save( $values );
		$warnings = RobotsTxt::lint( $body );
		Notices::flash( $warnings ? 'warning' : 'success', $warnings ? implode( ' ', $warnings ) : __( 'robots.txt saved.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Adds a redirect.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function save_redirect( array $post ) {
		$result = Redirects::save(
			array(
				'source'     => isset( $post['source'] ) && is_string( $post['source'] ) ? $post['source'] : '',
				'target'     => isset( $post['target'] ) && is_string( $post['target'] ) ? $post['target'] : '',
				'code'       => Actions::int( $post, 'code' ),
				'match_type' => Actions::text( $post, 'match_type' ),
			)
		);
		if ( is_wp_error( $result ) ) {
			Notices::flash( 'error', $result->get_error_message() );
		} else {
			Notices::flash( 'success', __( 'Redirect saved.', 'llm-pulse' ) );
		}
		return null;
	}

	/**
	 * Deletes redirects.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function delete_redirect( array $post ) {
		$n = Redirects::delete( isset( $post['ids'] ) ? (array) $post['ids'] : array() );
		/* translators: %d: redirects. */
		Notices::flash( 'success', sprintf( _n( '%d redirect deleted.', '%d redirects deleted.', $n, 'llm-pulse' ), $n ) );
		return null;
	}

	/**
	 * Saves redirect options.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function save_redirect_options( array $post ) {
		Toolkit::save(
			array(
				'redirect_slugs' => ! empty( $post['redirect_slugs'] ),
				'log_404'        => ! empty( $post['log_404'] ),
			)
		);
		Notices::flash( 'success', __( 'Saved.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Imports CSV lines.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function import_redirect_csv( array $post ) {
		$r = Redirects::import_csv( isset( $post['csv'] ) && is_string( $post['csv'] ) ? substr( $post['csv'], 0, 500000 ) : '' );
		/* translators: %d: redirects imported. */
		$msg = sprintf( _n( '%d redirect imported.', '%d redirects imported.', (int) $r['added'], 'llm-pulse' ), (int) $r['added'] );
		/* translators: %d: lines rejected. */
		$msg .= ' ' . sprintf( _n( '%d line rejected.', '%d lines rejected.', (int) $r['errors'], 'llm-pulse' ), (int) $r['errors'] );
		Notices::flash( $r['errors'] ? 'warning' : 'success', $msg );
		return null;
	}

	/**
	 * Downloads redirects as CSV.
	 */
	public static function export_redirects() {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="llmpulse-redirects-' . gmdate( 'Y-m-d' ) . '.csv"' );
		echo Redirects::export_csv(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV attachment download (text/csv + nosniff) with formula guard.
		exit;
	}

	/**
	 * Redirects a recorded 404.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function redirect_404( array $post ) {
		$row = Redirects::get_404( Actions::int( $post, 'id' ) );
		if ( ! $row ) {
			return null;
		}
		$result = Redirects::save(
			array(
				'source' => $row['path'],
				'target' => isset( $post['target'] ) && is_string( $post['target'] ) ? $post['target'] : '',
				'code'   => 301,
				'origin' => '404',
			)
		);
		if ( is_wp_error( $result ) ) {
			Notices::flash( 'error', $result->get_error_message() );
		} else {
			Notices::flash( 'success', __( 'Redirect saved.', 'llm-pulse' ) );
		}
		return null;
	}

	/**
	 * Clears 404 rows.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function clear_404( array $post ) {
		Redirects::clear_404( isset( $post['ids'] ) ? (array) $post['ids'] : array() );
		Notices::flash( 'success', __( 'Done.', 'llm-pulse' ) );
		return null;
	}

	/**
	 * Saves the bulk editor (into the fields of the plugin that owns SEO).
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function save_bulk( array $post ) {
		$target = PostFields::write_target();
		$saved  = 0;
		if ( '' === $target['title'] ) {
			return null;
		}
		foreach ( isset( $post['seo'] ) && is_array( $post['seo'] ) ? $post['seo'] : array() as $id => $fields ) {
			$id = absint( $id );
			if ( ! $id || ! is_array( $fields ) || ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			$changed = false;
			foreach ( array( 'title' => 'sanitize_text_field', 'description' => 'sanitize_textarea_field' ) as $field => $clean ) {
				if ( ! isset( $fields[ $field ] ) || ! is_scalar( $fields[ $field ] ) ) {
					continue;
				}
				$value   = trim( call_user_func( $clean, (string) $fields[ $field ] ) );
				$current = (string) get_post_meta( $id, $target[ $field ], true );
				if ( $value === $current ) {
					continue;
				}
				if ( '' === $value ) {
					delete_post_meta( $id, $target[ $field ] );
				} else {
					update_post_meta( $id, $target[ $field ], $value );
				}
				$changed = true;
			}
			$saved += $changed ? 1 : 0;
		}
		/* translators: %d: pages. */
		Notices::flash( 'success', sprintf( _n( '%d page updated.', '%d pages updated.', $saved, 'llm-pulse' ), $saved ) );
		return null;
	}

	/**
	 * Saves alt texts.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function save_alt( array $post ) {
		$saved = 0;
		foreach ( isset( $post['alt'] ) && is_array( $post['alt'] ) ? $post['alt'] : array() as $id => $alt ) {
			$id  = absint( $id );
			$alt = is_scalar( $alt ) ? sanitize_text_field( (string) $alt ) : '';
			if ( $id && '' !== $alt && 'attachment' === get_post_type( $id ) && current_user_can( 'edit_post', $id ) ) {
				update_post_meta( $id, '_wp_attachment_image_alt', $alt );
				++$saved;
			}
		}
		/* translators: %d: images. */
		Notices::flash( 'success', sprintf( _n( '%d alt text saved.', '%d alt texts saved.', $saved, 'llm-pulse' ), $saved ) );
		return null;
	}

	/**
	 * Runs an import.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function run_import( array $post ) {
		$source = sanitize_key( Actions::text( $post, 'source' ) );
		$names  = Import::names();
		if ( ! isset( $names[ $source ] ) ) {
			return null;
		}
		$what      = isset( $post['what'] ) ? array_map( 'sanitize_key', (array) $post['what'] ) : array();
		$overwrite = ! empty( $post['overwrite'] );
		$done      = array();
		if ( in_array( 'posts', $what, true ) && isset( Import::post_keys()[ $source ] ) ) {
			$n = Import::import_posts( $source, $overwrite );
			/* translators: %d: pages. */
			$done[] = sprintf( _n( '%d page', '%d pages', $n, 'llm-pulse' ), $n );
		}
		if ( in_array( 'settings', $what, true ) ) {
			$n = Import::import_settings( $source, $overwrite );
			/* translators: %d: settings. */
			$done[] = sprintf( _n( '%d setting', '%d settings', $n, 'llm-pulse' ), $n );
		}
		if ( in_array( 'redirects', $what, true ) ) {
			$r = Import::import_redirects( $source, $overwrite );
			/* translators: %d: redirects. */
			$done[] = sprintf( _n( '%d redirect', '%d redirects', $r['added'], 'llm-pulse' ), $r['added'] );
		}
		/* translators: 1: plugin name, 2: what was imported. */
		Notices::flash( 'success', sprintf( __( 'Imported from %1$s: %2$s.', 'llm-pulse' ), $names[ $source ], $done ? implode( ', ', $done ) : '0' ) );
		return null;
	}

	/**
	 * Queues the latest pages for IndexNow and sends them.
	 *
	 * @return null
	 */
	public static function indexnow_now() {
		$posts = get_posts(
			array(
				'post_type'   => EditorPanel::post_types(),
				'post_status' => 'publish',
				'numberposts' => 100,
			)
		);
		foreach ( $posts as $p ) {
			IndexNow::queue( get_permalink( $p ) );
		}
		$r      = IndexNow::flush();
		$status = isset( $r['status'] ) ? (int) $r['status'] : 0;
		/* translators: 1: URLs, 2: HTTP status. */
		Notices::flash( $status >= 200 && $status < 300 ? 'success' : 'warning', sprintf( _n( '%1$d URL submitted to IndexNow (HTTP %2$d).', '%1$d URLs submitted to IndexNow (HTTP %2$d).', (int) $r['sent'], 'llm-pulse' ), (int) $r['sent'], $status ) );
		return null;
	}

	/**
	 * Analyzes every published page.
	 *
	 * @return null
	 */
	public static function analyze_all() {
		$n = Analysis::analyze_all( 1000 );
		/* translators: %d: pages. */
		Notices::flash( 'success', sprintf( _n( '%d page analyzed.', '%d pages analyzed.', $n, 'llm-pulse' ), $n ) );
		return null;
	}

	/**
	 * Saves verification files and ads.txt.
	 *
	 * @param array $post POST.
	 * @return null
	 */
	public static function save_files( array $post ) {
		$google = strtolower( trim( Actions::text( $post, 'google_html_file' ) ) );
		$bing   = preg_replace( '/[^A-Fa-f0-9]/', '', Actions::text( $post, 'bing_xml_code' ) );
		$values = array(
			'google_html_file' => preg_match( '/^google[a-z0-9]{8,40}\.html$/', $google ) ? $google : '',
			'bing_xml_code'    => strlen( $bing ) >= 16 && strlen( $bing ) <= 64 ? strtoupper( $bing ) : '',
		);
		if ( '' === SiteFiles::ads_owner() ) {
			$values['ads_txt']     = SiteFiles::clean_ads( isset( $post['ads_txt'] ) ? (string) $post['ads_txt'] : '' );
			$values['app_ads_txt'] = SiteFiles::clean_ads( isset( $post['app_ads_txt'] ) ? (string) $post['app_ads_txt'] : '' );
		}
		if ( array_filter( $values, 'strlen' ) ) {
			$o                          = Toolkit::options();
			$o['enabled']['site_files'] = true;
			$values['enabled']          = $o['enabled'];
		}
		Toolkit::save( $values );
		$bad = ( '' !== $google && '' === $values['google_html_file'] ) || ( '' !== $bing && '' === $values['bing_xml_code'] );
		Notices::flash( $bad ? 'warning' : 'success', $bad ? __( 'A verification value did not look right and was not saved.', 'llm-pulse' ) : __( 'Saved.', 'llm-pulse' ) );
		return null;
	}
}
