<?php
/**
 * Answers: the AI responses behind every metric, with the mention/citation
 * matrix filters, full-text search, answer detail, executions and the raw
 * mention and citation records.
 *
 * @package LLMPulse
 */

namespace LLMPulse\Admin\Pages;

use LLMPulse\Admin\Page;
use LLMPulse\Admin\View;
use LLMPulse\Api\Api;
use LLMPulse\Support\Format;
use LLMPulse\Support\I18n;
use LLMPulse\Support\Markdown;
use LLMPulse\Support\Settings;
use LLMPulse\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Answers page.
 */
final class Answers extends Page {

	/** @inheritDoc */
	public function slug() {
		return 'answers';
	}

	/** @inheritDoc */
	public function title() {
		return __( 'AI Answers', 'llm-pulse' );
	}

	/** @inheritDoc */
	public function tabs() {
		if ( $this->arg( 'answer' ) ) {
			return array();
		}
		return array(
			'answers'    => __( 'Answers', 'llm-pulse' ),
			'executions' => __( 'Executions', 'llm-pulse' ),
			'records'    => __( 'Mentions and citations', 'llm-pulse' ),
		);
	}

	/** @inheritDoc */
	public function filter_names() {
		return $this->arg( 'answer' ) ? array() : array( 'range', 'model', 'country', 'language', 'tag', 'brand_kind' );
	}

	/** @inheritDoc */
	protected function app_link() {
		return Settings::app_url( '/app/responses' );
	}

	/** @inheritDoc */
	public function base_url( array $args = array(), $keep_filters = true ) {
		$extra = array();
		foreach ( array( 'prompt', 'mention_filter', 'citation_filter', 'q', 'kind', 'competitors' ) as $k ) {
			if ( '' !== $this->arg( $k ) ) {
				$extra[ $k ] = $this->arg( $k );
			}
		}
		return parent::base_url( array_merge( $extra, $args ), $keep_filters );
	}

	/** @inheritDoc */
	protected function content() {
		if ( $this->arg( 'answer' ) ) {
			$this->detail( (int) $this->arg( 'answer' ) );
			return;
		}
		switch ( $this->current_tab() ) {
			case 'executions':
				$this->executions();
				break;
			case 'records':
				$this->records();
				break;
			default:
				$this->answers();
		}
	}

	/**
	 * Extra matrix filters.
	 *
	 * @return array
	 */
	private function matrix() {
		$mention = array(
			''                        => __( 'Any mention', 'llm-pulse' ),
			'mentions_you'            => __( 'Mentions you', 'llm-pulse' ),
			'not_mentions_you'        => __( 'Does not mention you', 'llm-pulse' ),
			'competitor_not_you'      => __( 'A competitor wins, you are absent', 'llm-pulse' ),
			'you_and_competitor'      => __( 'You and a competitor', 'llm-pulse' ),
			'you_not_competitor'      => __( 'Only you', 'llm-pulse' ),
			'no_brands'               => __( 'No tracked brand', 'llm-pulse' ),
		);
		$citation = array(
			''                   => __( 'Any citation', 'llm-pulse' ),
			'cites_you'          => __( 'Cites your site', 'llm-pulse' ),
			'not_cites_you'      => __( 'Does not cite your site', 'llm-pulse' ),
			'competitor_not_you' => __( 'Cites a competitor, not you', 'llm-pulse' ),
			'no_citations'       => __( 'No sources at all', 'llm-pulse' ),
		);
		return array( $mention, $citation );
	}

	/**
	 * Answers list.
	 */
	private function answers() {
		list( $mention, $citation ) = $this->matrix();
		$mf     = $this->arg( 'mention_filter' );
		$cf     = $this->arg( 'citation_filter' );
		$q      = $this->arg( 'q' );
		$prompt = (int) $this->arg( 'prompt' );
		echo '<form method="get" class="llmpulse-toolbar" id="llmpulse-answers-search"><input type="hidden" name="page" value="llmpulse-answers" />';
		foreach ( array( 'range', 'from', 'to', 'model', 'country', 'language', 'tag', 'brand_kind', 'prompt' ) as $k ) {
			if ( '' !== $this->arg( $k ) ) {
				echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $this->arg( $k ) ) . '" />';
			}
		}
		View::render_select( 'mention_filter', $mention, isset( $mention[ $mf ] ) ? $mf : '' );
		View::render_select( 'citation_filter', $citation, isset( $citation[ $cf ] ) ? $cf : '' );
		echo '<input type="search" name="q" value="' . esc_attr( $q ) . '" placeholder="' . esc_attr__( 'Search inside AI answers', 'llm-pulse' ) . '" class="llmpulse-search" /> <button class="button">' . esc_html__( 'Filter', 'llm-pulse' ) . '</button></form>';

		$page  = $this->paged();
		$query = $this->query_window(
			array(
				'page'      => $page,
				'per_page'  => 20,
				'no_result' => 'false',
			)
		);
		if ( isset( $mention[ $mf ] ) && $mf ) {
			$query['mention_filter'] = $mf;
		}
		if ( isset( $citation[ $cf ] ) && $cf ) {
			$query['citation_filter'] = $cf;
		}
		if ( $q ) {
			$query['query'] = $q;
		}
		if ( $prompt ) {
			$query['prompt'] = $prompt;
		}
		$this->section(
			'',
			function () use ( $query, $page, $q ) {
				$data = Api::get( '/answers', $query );
				if ( $q ) {
					/* translators: 1: number of answers, 2: search text. */
					echo '<p><strong>' . esc_html( sprintf( _n( '%1$s AI answer contains "%2$s".', '%1$s AI answers contain "%2$s".', (int) $data['total'], 'llm-pulse' ), number_format_i18n( (int) $data['total'] ), $q ) ) . '</strong></p>';
				}
				View::table(
					array(
						'prompt'  => array(
							'label'  => __( 'Prompt and answer', 'llm-pulse' ),
							'render' => function ( $r ) {
								$text = isset( $r['snippet'] ) ? $r['snippet'] : ( isset( $r['response'] ) ? $r['response'] : '' );
								return '<a href="' . esc_url( $this->base_url( array( 'answer' => $r['id'] ), false ) ) . '"><strong>' . esc_html( $r['prompt_text'] ) . '</strong></a><br><span class="description">' . esc_html( Format::excerpt( \LLMPulse\Support\Markdown::plain( $text ), 220 ) ) . '</span>';
							},
						),
						'model'   => array(
							'label'  => __( 'AI model', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return View::model( $r['model'] );
							},
						),
						'counts'  => array(
							'label'   => I18n::metric( 'mentions' ) . ' / ' . I18n::metric( 'citations' ),
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( ( isset( $r['mentions_count'] ) ? (int) $r['mentions_count'] : 0 ) . ' / ' . ( isset( $r['citations_count'] ) ? (int) $r['citations_count'] : 0 ) );
							},
						),
						'date'    => array(
							'label'  => __( 'Date', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( Format::date( $r['executed_at'] ) );
							},
						),
					),
					self::rows( $data ),
					array( 'empty' => __( 'No AI answers match these filters.', 'llm-pulse' ) )
				);
				View::pagination( $page, 20, isset( $data['total'] ) ? $data['total'] : 0, $this->base_url() );
			}
		);
	}

	/**
	 * One answer.
	 *
	 * @param int $id Answer id.
	 */
	private function detail( $id ) {
		$a = Api::get( '/answers/' . $id, array( 'include_source_page_details' => 'true' ) );
		echo '<p><a href="' . esc_url( View::page_url( 'answers' ) ) . '">← ' . esc_html__( 'All answers', 'llm-pulse' ) . '</a></p>';
		$names = $this->highlight_terms();
		echo '<div class="llmpulse-grid llmpulse-grid--main">';
		$this->section(
			$a['prompt_text'],
			static function () use ( $a, $names ) {
				echo '<div class="llmpulse-meta-list">';
				View::render_model( $a['model'] );
				echo '<span>' . esc_html( Format::date( $a['executed_at'], true ) ) . '</span>';
				if ( ! empty( $a['locale'] ) ) {
					echo '<span>' . esc_html( I18n::country( $a['locale']['country_code'] ) . ' · ' . I18n::language( $a['locale']['language_code'] ) ) . '</span>';
				}
				View::render_external( isset( $a['app_url'] ) ? $a['app_url'] : '', __( 'Open in LLM Pulse', 'llm-pulse' ) );
				echo '</div>';
				if ( ! empty( $a['no_result'] ) ) {
					View::render_badge( 'declined' === ( isset( $a['no_result_reason'] ) ? $a['no_result_reason'] : '' ) ? __( 'Declined', 'llm-pulse' ) : __( 'No answer', 'llm-pulse' ), 'warn' );
				}
				echo '<div class="llmpulse-answer">' . wp_kses( self::highlight( Markdown::to_html( (string) $a['response'] ), $names ), View::allowed_html() ) . '</div>';
				if ( ! empty( $a['fan_out_queries'] ) ) {
					echo '<h3>' . esc_html__( 'What the model searched for', 'llm-pulse' ) . '</h3><div class="llmpulse-chips">';
					foreach ( $a['fan_out_queries'] as $fq ) {
						echo '<span class="llmpulse-chip">' . esc_html( $fq ) . '</span>';
					}
					echo '</div>';
				}
			},
			array( 'class' => 'llmpulse-span-2' )
		);
		$this->section(
			__( 'Brands in this answer', 'llm-pulse' ),
			static function () use ( $a ) {
				echo '<ul>';
				foreach ( isset( $a['mentions'] ) ? $a['mentions'] : array() as $m ) {
					echo '<li>';
					View::render_badge( __( 'Your brand', 'llm-pulse' ), 'brand' );
					/* translators: %d: position. */
					echo ' ' . esc_html( implode( ', ', (array) $m['keywords'] ) ) . ' · ' . esc_html( sprintf( __( 'position %d', 'llm-pulse' ), (int) $m['position'] ) ) . '</li>';
				}
				foreach ( isset( $a['competitor_mentions'] ) ? $a['competitor_mentions'] : array() as $m ) {
					/* translators: %d: position. */
					echo '<li>' . esc_html( $m['competitor_name'] ) . ' · ' . esc_html( sprintf( __( 'position %d', 'llm-pulse' ), (int) $m['position'] ) ) . '</li>';
				}
				echo '</ul>';
				if ( empty( $a['mentions'] ) ) {
					echo '<p class="description">' . esc_html__( 'Your brand is not mentioned in this answer.', 'llm-pulse' ) . '</p>';
				}
				if ( ! empty( $a['sentiments'] ) ) {
					echo '<h3>' . esc_html__( 'Sentiment', 'llm-pulse' ) . '</h3><ul>';
					foreach ( $a['sentiments'] as $s ) {
						if ( empty( $s['analysis'] ) ) {
							continue;
						}
						echo '<li>';
						View::render_status( $s['analysis'] );
						echo ' ' . esc_html( ! empty( $s['is_brand_sentiment'] ) ? __( 'Your brand', 'llm-pulse' ) : '' );
						if ( ! empty( $s['comment'] ) ) {
							echo '<br><small>' . esc_html( $s['comment'] ) . '</small>';
						}
						echo '</li>';
					}
					echo '</ul>';
				}
			}
		);
		echo '</div>';

		$this->section(
			__( 'Sources cited', 'llm-pulse' ),
			static function () use ( $a ) {
				View::table(
					array(
						'position' => array(
							'label'   => '#',
							'numeric' => true,
							'render'  => static function ( $r ) {
								return esc_html( $r['position'] ? (string) $r['position'] : '–' );
							},
						),
						'url'      => array(
							'label'  => __( 'Source', 'llm-pulse' ),
							'render' => static function ( $r ) {
								$post = Url::to_post_id( $r['url'] );
								$own  = ! empty( $r['is_owned'] ) ? ' ' . View::badge( __( 'Your site', 'llm-pulse' ), 'brand' ) : ( ! empty( $r['is_competitor'] ) ? ' ' . View::badge( __( 'Competitor', 'llm-pulse' ), 'warn' ) : '' );
								$link = $post ? ' · <a href="' . esc_url( (string) get_edit_post_link( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a>' : '';
								return '<a href="' . esc_url( $r['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( Format::excerpt( $r['url'], 90 ) ) . '</a>' . $own . $link;
							},
						),
						'domain'   => array( 'label' => __( 'Domain', 'llm-pulse' ) ),
						'mentions' => array(
							'label'  => __( 'Names you?', 'llm-pulse' ),
							'render' => static function ( $r ) {
								if ( ! isset( $r['page_details']['page_mentions']['brand_mentioned'] ) || null === $r['page_details']['page_mentions']['brand_mentioned'] ) {
									return '–';
								}
								return $r['page_details']['page_mentions']['brand_mentioned'] ? View::badge( __( 'Yes', 'llm-pulse' ), 'good' ) : View::badge( __( 'No', 'llm-pulse' ), 'bad' );
							},
						),
					),
					isset( $a['sources'] ) ? $a['sources'] : array(),
					array( 'empty' => __( 'This answer cites no sources.', 'llm-pulse' ) )
				);
			}
		);

		if ( ! empty( $a['shopping_products'] ) || ! empty( $a['local_businesses'] ) || ! empty( $a['brand_entities'] ) ) {
			echo '<div class="llmpulse-grid llmpulse-grid--2">';
			if ( ! empty( $a['shopping_products'] ) ) {
				$this->section(
					__( 'Shopping products in this answer', 'llm-pulse' ),
					static function () use ( $a ) {
						View::table(
							array(
								'title' => array(
									'label'  => __( 'Product', 'llm-pulse' ),
									'render' => static function ( $r ) {
										return '<a href="' . esc_url( $r['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $r['title'] ) . '</a>' . ( ! empty( $r['is_owned'] ) ? ' ' . View::badge( __( 'Yours', 'llm-pulse' ), 'brand' ) : '' );
									},
								),
								'price' => array(
									'label'   => __( 'Price', 'llm-pulse' ),
									'numeric' => true,
									'render'  => static function ( $r ) {
										return esc_html( isset( $r['price'] ) ? Format::number( $r['price'], 2 ) . ' ' . $r['currency'] : '–' );
									},
								),
								'rating' => array(
									'label'   => __( 'Rating', 'llm-pulse' ),
									'numeric' => true,
									'render'  => static function ( $r ) {
										return esc_html( isset( $r['rating_value'] ) ? Format::number( $r['rating_value'], 1 ) . '/' . Format::number( $r['rating_max'], 0 ) : '–' );
									},
								),
							),
							$a['shopping_products']
						);
					}
				);
			}
			if ( ! empty( $a['local_businesses'] ) ) {
				$this->section(
					__( 'Local businesses in this answer', 'llm-pulse' ),
					static function () use ( $a ) {
						View::table(
							array(
								'title'   => array( 'label' => __( 'Business', 'llm-pulse' ) ),
								'address' => array( 'label' => __( 'Address', 'llm-pulse' ) ),
								'rating'  => array(
									'label'  => __( 'Rating', 'llm-pulse' ),
									'render' => static function ( $r ) {
										return esc_html( isset( $r['rating_value'] ) ? Format::number( $r['rating_value'], 1 ) : '–' );
									},
								),
							),
							$a['local_businesses']
						);
					}
				);
			}
			if ( ! empty( $a['brand_entities'] ) ) {
				$this->section(
					__( 'Brand cards shown by the AI', 'llm-pulse' ),
					static function () use ( $a ) {
						foreach ( $a['brand_entities'] as $e ) {
							echo '<div class="llmpulse-item"><h3>' . esc_html( $e['title'] );
							if ( ! empty( $e['is_owned'] ) ) {
								echo ' ';
								View::render_badge( __( 'Yours', 'llm-pulse' ), 'brand' );
							}
							echo '</h3>' . wp_kses_post( Markdown::to_html( isset( $e['markdown'] ) ? (string) $e['markdown'] : '' ) ) . '</div>';
						}
					}
				);
			}
			echo '</div>';
		}
	}

	/**
	 * Names to highlight: the brand's and the competitors'.
	 *
	 * @return array { brand: string[], competitors: string[] }
	 */
	private function highlight_terms() {
		$brand   = array( Settings::get( 'project_name' ) );
		$project = Api::try_get( '/dimensions/projects/' . Api::pid() );
		if ( ! empty( $project['matching_names'] ) ) {
			$brand = array_merge( $brand, (array) $project['matching_names'] );
		}
		$comp = array();
		foreach ( self::rows( Api::try_get( '/dimensions/competitors' ), 'competitors' ) as $c ) {
			$comp[] = $c['name'];
			foreach ( isset( $c['matching_names'] ) ? (array) $c['matching_names'] : array() as $n ) {
				$comp[] = $n;
			}
		}
		return array(
			'brand'       => array_values( array_unique( array_filter( $brand ) ) ),
			'competitors' => array_values( array_unique( array_filter( $comp ) ) ),
		);
	}

	/**
	 * Wraps names in <mark> outside of tags.
	 *
	 * @param string $html  Sanitized HTML.
	 * @param array  $names Terms.
	 * @return string
	 */
	public static function highlight( $html, array $names ) {
		foreach ( array( 'brand' => 'is-brand', 'competitors' => 'is-competitor' ) as $key => $class ) {
			$terms = isset( $names[ $key ] ) ? $names[ $key ] : array();
			usort(
				$terms,
				static function ( $a, $b ) {
					return strlen( $b ) - strlen( $a );
				}
			);
			$terms = array_filter(
				$terms,
				static function ( $t ) {
					return strlen( $t ) >= 3;
				}
			);
			if ( ! $terms ) {
				continue;
			}
			$pattern = '/(?<![\w-])(' . implode( '|', array_map( static function ( $t ) { return preg_quote( esc_html( $t ), '/' ); }, $terms ) ) . ')(?![\w-])(?![^<]*>)/iu';
			$html    = (string) preg_replace( $pattern, '<mark class="' . $class . '">$1</mark>', $html );
		}
		return $html;
	}

	/**
	 * Raw executions.
	 */
	private function executions() {
		$this->section(
			'',
			function () {
				$page = $this->paged();
				$data = Api::get( '/dimensions/prompt_executions', $this->query_window( array( 'page' => $page, 'per_page' => 25 ) ) );
				View::table(
					array(
						'id'       => array(
							'label'  => __( 'Answer', 'llm-pulse' ),
							'render' => function ( $r ) {
								return '<a href="' . esc_url( $this->base_url( array( 'answer' => $r['id'] ), false ) ) . '">#' . esc_html( $r['id'] ) . '</a>';
							},
						),
						'prompt'   => array(
							'label'  => __( 'Prompt', 'llm-pulse' ),
							'render' => static function ( $r ) {
								// Executions carry the prompt's id, not its text.
								return '<a href="' . esc_url( View::page_url( 'answers', array( 'prompt' => $r['prompt_id'] ) ) ) . '">#' . esc_html( $r['prompt_id'] ) . '</a>';
							},
						),
						'model'    => array(
							'label'  => __( 'AI model', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return View::model( $r['model'] );
							},
						),
						'mention'  => array(
							'label'  => __( 'Mentions you', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return ! empty( $r['has_mention'] ) ? View::badge( __( 'Yes', 'llm-pulse' ), 'good' ) : View::badge( __( 'No', 'llm-pulse' ) );
							},
						),
						'citation' => array(
							'label'  => __( 'Cites you', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return ! empty( $r['has_citation'] ) ? View::badge( __( 'Yes', 'llm-pulse' ), 'good' ) : View::badge( __( 'No', 'llm-pulse' ) );
							},
						),
						'date'     => array(
							'label'  => __( 'Date', 'llm-pulse' ),
							'render' => static function ( $r ) {
								return esc_html( Format::date( $r['executed_at'], true ) );
							},
						),
					),
					self::rows( $data )
				);
				View::pagination( $page, 25, isset( $data['total'] ) ? $data['total'] : 0, $this->base_url() );
			}
		);
	}

	/**
	 * Mention and citation records.
	 */
	private function records() {
		$kinds = array(
			'all_mentions'          => __( 'All mentions (you and competitors)', 'llm-pulse' ),
			'mentions'              => __( 'Your mentions', 'llm-pulse' ),
			'competitor_mentions'   => __( 'Competitor mentions', 'llm-pulse' ),
			'all_citations'         => __( 'All citations (you and competitors)', 'llm-pulse' ),
			'citations'             => __( 'Your citations', 'llm-pulse' ),
			'competitor_citations'  => __( 'Competitor citations', 'llm-pulse' ),
		);
		$kind = $this->arg( 'kind', 'all_mentions' );
		$kind = isset( $kinds[ $kind ] ) ? $kind : 'all_mentions';
		echo '<form method="get" class="llmpulse-toolbar"><input type="hidden" name="page" value="llmpulse-answers" /><input type="hidden" name="tab" value="records" />';
		View::render_select( 'kind', $kinds, $kind );
		echo ' <button class="button">' . esc_html__( 'Show', 'llm-pulse' ) . '</button></form>';
		$this->section(
			$kinds[ $kind ],
			function () use ( $kind ) {
				$page    = $this->paged();
				$data    = Api::get( '/dimensions/' . $kind, $this->query( array( 'page' => $page, 'per_page' => 25 ) ) );
				$columns = array(
					'actor' => array(
						'label'  => __( 'Brand', 'llm-pulse' ),
						'render' => static function ( $r ) {
							// Competitor rows carry the competitor's name; the brand's rows are yours.
							if ( ! empty( $r['competitor_id'] ) || ( isset( $r['actor_type'] ) && 'competitor' === $r['actor_type'] ) ) {
								return esc_html( isset( $r['name'] ) ? (string) $r['name'] : '' );
							}
							return View::badge( __( 'Your brand', 'llm-pulse' ), 'brand' );
						},
					),
				);
				// Citation rows add the cited URL and its position; mention rows have neither.
				if ( false !== strpos( $kind, 'citations' ) ) {
					$columns['detail'] = array(
						'label'  => __( 'Mention or URL', 'llm-pulse' ),
						'render' => static function ( $r ) {
							return '<a href="' . esc_url( $r['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( Format::excerpt( $r['url'], 80 ) ) . '</a>';
						},
					);
					$columns['pos']    = array(
						'label'   => __( 'Position', 'llm-pulse' ),
						'numeric' => true,
						'render'  => static function ( $r ) {
							return esc_html( $r['position'] ? (string) $r['position'] : '–' );
						},
					);
				}
				// The rows name the answer, not its prompt or model: the answer shows both.
				$columns['answer'] = array(
					'label'  => __( 'Answer', 'llm-pulse' ),
					'render' => function ( $r ) {
						return '<a href="' . esc_url( $this->base_url( array( 'answer' => $r['prompt_execution_id'] ), false ) ) . '">#' . esc_html( $r['prompt_execution_id'] ) . '</a>';
					},
				);
				$columns['date']   = array(
					'label'  => __( 'Date', 'llm-pulse' ),
					'render' => static function ( $r ) {
						return esc_html( Format::date( $r['created_at'] ) );
					},
				);
				View::table( $columns, self::rows( $data ) );
				View::pagination( $page, 25, isset( $data['total'] ) ? $data['total'] : 0, $this->base_url() );
			}
		);
	}
}
