<?php
/**
 * Story Planner: divides an Arabic story into scenes.
 *
 * Planning runs through a provider abstraction so any AI backend can be
 * plugged in via the `aks_story_planner` filter. When no provider is
 * configured (or a provider fails / returns invalid JSON) the deterministic
 * local planner is used. The deterministic planner only ever references
 * animation ids that are actually registered for the selected characters.
 *
 * @package ai-kids-studio-core
 */

defined( 'ABSPATH' ) || exit;

class AKS_Core_Story_Planner {

	/** Arabic keywords mapped to animation categories. */
	private const KEYWORD_CATEGORIES = array(
		'walk'  => array( 'مشى', 'مشت', 'يمشي', 'ذهب', 'تذهب', 'سار', 'يسير', 'دخل', 'دخلت', 'رجع', 'عاد', 'ركض', 'جرى', 'يجري', 'طار' ),
		'talk'  => array( 'قال', 'قالت', 'يقول', 'تقول', 'تكلم', 'سأل', 'سألت', 'أجاب', 'أجابت', 'صاح', 'نادى', 'همس' ),
		'emote' => array( 'فرح', 'فرحت', 'ضحك', 'ابتسم', 'ابتسمت', 'حزن', 'حزنت', 'بكى', 'بكت', 'غضب', 'خاف', 'خافت', 'دهش', 'اندهش' ),
	);

	/**
	 * Plan scenes for a story.
	 *
	 * @return array{ source: string, scenes: array, validation: array }
	 */
	public static function plan( string $story_text, array $character_ids, array $background_ids, int $episode_id ): array {
		$context = self::build_context( $story_text, $character_ids, $background_ids );

		// Provider abstraction: `aks_story_planner` receives the context and
		// returns array{scenes: [], usage?: []} on success, a WP_Error on
		// provider failure, or null when no provider is configured.
		$provider_result = apply_filters( 'aks_story_planner', null, $context );
		$source          = 'fallback';
		$ai_error        = '';
		$ai_usage        = null;

		if ( is_wp_error( $provider_result ) ) {
			// Provider configured but FAILED: fall back, but report the reason —
			// fallback scenes are never presented as AI scenes.
			$ai_error = $provider_result->get_error_code() . ': ' . $provider_result->get_error_message();
		} elseif ( is_array( $provider_result ) && ! empty( $provider_result['scenes'] ) ) {
			$validated = self::validate_ai_scenes( $provider_result['scenes'], $context );
			if ( ! empty( $validated ) ) {
				$scenes    = $validated;
				$source    = 'ai';
				$ai_usage  = $provider_result['usage'] ?? null;
			} else {
				$ai_error = 'aks_ai_validation: ' . __( 'The AI plan referenced no usable scenes; the deterministic planner was used instead.', 'ai-kids-studio-core' );
			}
		}

		if ( ! isset( $scenes ) ) {
			$scenes = self::deterministic_plan( $context );
		}

		$scenes = AKS_Core_Scenes::sanitize_scenes( $scenes, $episode_id );
		$scenes = self::renumber( $scenes );

		$result = array(
			'source'     => $source,
			'scenes'     => $scenes,
			'validation' => self::validate_scene_list( $scenes, $context ),
		);
		if ( '' !== $ai_error ) {
			$result['ai_error'] = $ai_error;
		}
		if ( null !== $ai_usage ) {
			$result['ai_usage'] = $ai_usage;
		}
		return $result;
	}

	/**
	 * Context passed to providers: story, selected entities and the
	 * animations that ACTUALLY exist for each character.
	 */
	private static function build_context( string $story_text, array $character_ids, array $background_ids ): array {
		$characters = array();
		foreach ( $character_ids as $cid ) {
			$character = AKS_Core_Characters::get_item( (int) $cid );
			if ( is_wp_error( $character ) ) {
				continue;
			}
			$characters[] = array(
				'id'         => $character['id'],
				'name'       => $character['name'],
				'animations' => AKS_Core_Animations::ids_for_character( (int) $cid ),
			);
		}
		$backgrounds = array();
		foreach ( $background_ids as $bid ) {
			$background = AKS_Core_Backgrounds::get_item( (int) $bid );
			if ( is_wp_error( $background ) ) {
				continue;
			}
			$backgrounds[] = array( 'id' => $background['id'], 'name' => $background['name'] );
		}
		return array(
			'story_text'  => $story_text,
			'characters'  => $characters,
			'backgrounds' => $backgrounds,
		);
	}

	/**
	 * Validate AI output: drop scenes referencing unknown entities or
	 * animations that are not in the character's real animation list.
	 */
	private static function validate_ai_scenes( array $scenes, array $context ): array {
		$known_characters = array();
		foreach ( $context['characters'] as $c ) {
			$known_characters[ $c['id'] ] = $c['animations'];
		}
		$known_backgrounds = array_column( $context['backgrounds'], 'id' );

		$clean = array();
		foreach ( $scenes as $scene ) {
			if ( ! is_array( $scene ) ) {
				continue;
			}
			$bg = (int) ( $scene['background_id'] ?? 0 );
			if ( ! in_array( $bg, $known_backgrounds, true ) ) {
				$scene['background_id'] = $known_backgrounds ? $known_backgrounds[0] : 0;
			}
			if ( ! empty( $scene['characters'] ) && is_array( $scene['characters'] ) ) {
				$kept = array();
				foreach ( $scene['characters'] as $c ) {
					$cid = (int) ( is_array( $c ) ? ( $c['character_id'] ?? ( $c['id'] ?? 0 ) ) : 0 );
					if ( ! isset( $known_characters[ $cid ] ) ) {
						continue;
					}
					if ( is_array( $c ) ) {
						$animation_id = (string) ( $c['animation_id'] ?? '' );
						if ( '' === $animation_id || ! in_array( $animation_id, $known_characters[ $cid ], true ) ) {
							$c['animation_id'] = $known_characters[ $cid ] ? $known_characters[ $cid ][0] : '';
						}
						$kept[] = $c;
					}
				}
				$scene['characters'] = $kept;
			}
			if ( ! empty( $scene['dialogue'] ) && is_array( $scene['dialogue'] ) ) {
				$dialogue = array();
				foreach ( $scene['dialogue'] as $d ) {
					if ( is_array( $d ) && isset( $d['text'] ) && '' !== trim( (string) $d['text'] ) ) {
						$did = (int) ( $d['character_id'] ?? 0 );
						if ( $did && ! isset( $known_characters[ $did ] ) ) {
							$d['character_id'] = 0; // Narrator.
						}
						$dialogue[] = $d;
					}
				}
				$scene['dialogue'] = $dialogue;
			}
			$clean[] = $scene;
		}
		return $clean;
	}

	/**
	 * Deterministic Arabic story splitter.
	 *
	 * Splits the story into sentences, groups sentences into scenes,
	 * assigns characters / backgrounds round-robin, extracts dialogue,
	 * picks animations by keyword category, and estimates durations.
	 */
	private static function deterministic_plan( array $context ): array {
		$story_text = $context['story_text'];
		$sentences  = self::split_arabic_sentences( $story_text );
		$sentences  = array_values( array_filter( array_map( 'trim', $sentences ) ) );

		$character_ids  = array_column( $context['characters'], 'id' );
		$background_ids = array_column( $context['backgrounds'], 'id' );

		$scenes        = array();
		$sentence_idx  = 0;
		$scene_number  = 1;
		$total         = count( $sentences );

		while ( $sentence_idx < $total ) {
			$chunk       = array_slice( $sentences, $sentence_idx, 2 );
			$sentence_idx += count( $chunk );
			$chunk_text  = implode( ' ', $chunk );

			// Duration: ~0.45s per Arabic word, clamped to 3-20 seconds.
			$word_count = count( preg_split( '/\s+/u', trim( $chunk_text ) ) ?: array() );
			$duration   = min( 20.0, max( 3.0, round( $word_count * 0.45, 1 ) ) );

			$background_id = $background_ids ? $background_ids[ ( $scene_number - 1 ) % count( $background_ids ) ] : 0;

			// Characters: rotate so scenes feature different characters,
			// but keep the protagonist in every scene.
			$scene_character_ids = array();
			if ( $character_ids ) {
				$scene_character_ids[] = $character_ids[0];
				if ( count( $character_ids ) > 1 ) {
					$second = $character_ids[ ( $scene_number ) % count( $character_ids ) ];
					if ( ! in_array( $second, $scene_character_ids, true ) ) {
						$scene_character_ids[] = $second;
					}
				}
			}

			// Dialogue: lines that contain «...» or a "name:" prefix are
			// spoken; the rest is narration.
			$dialogue = self::extract_dialogue( $chunk, $character_ids, $chunk_text );

			// Animations from keywords.
			$category = self::guess_category( $chunk_text, (bool) $dialogue );
			$characters = array();
			$pos_x      = -1.5;
			foreach ( $scene_character_ids as $i => $cid ) {
				$available   = AKS_Core_Animations::ids_for_character( (int) $cid );
				$animation_id = self::pick_animation( (int) $cid, $category, $available, (bool) $dialogue );
				$characters[] = array(
					'character_id' => (int) $cid,
					'animation_id' => $animation_id,
					'position'     => array( round( $pos_x, 2 ), 0, 0 ),
					'scale'        => 1,
				);
				$pos_x       += 3.0;
			}

			$camera_type = ( 1 === $scene_number % 3 ) ? 'wide' : ( ( 2 === $scene_number % 3 ) ? 'front' : 'close' );

			$scenes[] = array(
				'scene_number'  => $scene_number,
				'title'         => self::make_title( $chunk_text, $scene_number ),
				'duration'      => $duration,
				'background_id' => $background_id,
				'characters'    => $characters,
				'dialogue'      => $dialogue,
				'camera'        => array(
					'type'     => $camera_type,
					'position' => 'close' === $camera_type ? array( 0, 1.5, 4 ) : array( 0, 2.5, 8 ),
					'target'   => array( 0, 1, 0 ),
					'zoom'     => 1,
				),
				'transition'    => 1 === $scene_number ? 'none' : 'fade',
				'sfx'           => 'walk' === $category ? array( 'footsteps' ) : array(),
			);
			$scene_number++;
		}

		return $scenes;
	}

	/** Split Arabic text into sentences on . ؟ ! ؛ and newlines. */
	private static function split_arabic_sentences( string $text ): array {
		$parts = preg_split( '/(?<=[.؟!؛])\s+|\n+/u', $text );
		return is_array( $parts ) ? $parts : array();
	}

	/** Extract dialogue lines from a chunk of sentences. */
	private static function extract_dialogue( array $chunk, array $character_ids, string $chunk_text ): array {
		$dialogue = array();
		$titles   = array();
		foreach ( $character_ids as $cid ) {
			$titles[ (int) $cid ] = get_the_title( (int) $cid );
		}
		foreach ( $chunk as $sentence ) {
			// «quoted» speech.
			if ( preg_match( '/«([^»]+)»/u', $sentence, $m ) ) {
				$speaker   = 0;
				$lower     = mb_strtolower( $sentence );
				foreach ( $titles as $cid => $title ) {
					if ( $title && str_contains( $lower, mb_strtolower( $title ) ) ) {
						$speaker = $cid;
						break;
					}
				}
				$dialogue[] = array( 'character_id' => $speaker, 'text' => trim( $m[1] ) );
				continue;
			}
			// name: speech.
			if ( preg_match( '/^([^\s:،]{2,20})\s*:\s*(.+)$/u', trim( $sentence ), $m ) ) {
				$speaker = 0;
				foreach ( $titles as $cid => $title ) {
					if ( $title && mb_strtolower( $title ) === mb_strtolower( $m[1] ) ) {
						$speaker = $cid;
						break;
					}
				}
				$dialogue[] = array( 'character_id' => $speaker, 'text' => trim( $m[2] ) );
			}
		}
		return $dialogue;
	}

	/** Guess an animation category from the text of a scene. */
	private static function guess_category( string $text, bool $has_dialogue ): string {
		foreach ( self::KEYWORD_CATEGORIES as $category => $keywords ) {
			foreach ( $keywords as $kw ) {
				if ( str_contains( $text, $kw ) ) {
					return $category;
				}
			}
		}
		return $has_dialogue ? 'talk' : 'idle';
	}

	/**
	 * Pick a real animation: prefer one of the character's registered
	 * animations in the desired category, else any registered animation,
	 * else empty string (never invents a clip).
	 */
	private static function pick_animation( int $character_id, string $category, array $available, bool $has_dialogue ): string {
		if ( empty( $available ) ) {
			return '';
		}
		$all = AKS_Core_Animations::all();
		$categorized = array();
		foreach ( $all as $anim ) {
			if ( in_array( (string) $anim['animation_id'], $available, true ) ) {
				$categorized[ (string) $anim['category'] ][] = (string) $anim['animation_id'];
			}
		}
		$wanted = array( $category, $has_dialogue ? 'talk' : 'idle', 'idle', key( $categorized ) ?: null );
		foreach ( array_filter( $wanted ) as $try ) {
			if ( ! empty( $categorized[ $try ] ) ) {
				return $categorized[ $try ][0];
			}
		}
		return (string) $available[0];
	}

	/** Short scene title from the first sentence. */
	private static function make_title( string $text, int $number ): string {
		$first = mb_substr( trim( $text ), 0, 40 );
		return $first ? $first : sprintf( 'Scene %d', $number );
	}

	private static function renumber( array $scenes ): array {
		foreach ( $scenes as $i => &$scene ) {
			$scene['scene_number'] = $i + 1;
		}
		return $scenes;
	}

	/** Validate a final scene list against the available entities. */
	private static function validate_scene_list( array $scenes, array $context ): array {
		$character_ids = array_column( $context['characters'], 'id' );
		$background_ids = array_column( $context['backgrounds'], 'id' );
		$issues = array();
		foreach ( $scenes as $scene ) {
			$n = (int) $scene['scene_number'];
			if ( ! in_array( (int) $scene['background_id'], $background_ids, true ) ) {
				$issues[] = array( 'scene' => $n, 'level' => 'error', 'code' => 'missing_background', 'message' => sprintf( __( 'Scene %d has no selected background.', 'ai-kids-studio-core' ), $n ) );
			}
			$scene_characters = array();
			foreach ( (array) $scene['characters'] as $c ) {
				if ( ! in_array( (int) $c['character_id'], $character_ids, true ) ) {
					$issues[] = array( 'scene' => $n, 'level' => 'error', 'code' => 'unknown_character', 'message' => sprintf( __( 'Scene %d references a character that was not selected.', 'ai-kids-studio-core' ), $n ) );
				} else {
					$scene_characters[] = (int) $c['character_id'];
					if ( empty( $c['animation_id'] ) ) {
						$issues[] = array( 'scene' => $n, 'level' => 'warning', 'code' => 'no_animation', 'message' => sprintf( __( 'Scene %d: a character has no animation assigned (no compatible animation is registered).', 'ai-kids-studio-core' ), $n ) );
					}
				}
			}
			if ( empty( $scene_characters ) ) {
				$issues[] = array( 'scene' => $n, 'level' => 'error', 'code' => 'no_characters', 'message' => sprintf( __( 'Scene %d has no characters.', 'ai-kids-studio-core' ), $n ) );
			}
		}
		return $issues;
	}
}
