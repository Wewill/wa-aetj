<?php
/**
 * Migration ponctuelle des artistes
 *
 * Champs du CPT `directory` (jardins) :
 *   sf_directory_artist_name / sf_directory_artist_bio
 * → taxonomie `directory-artist` (nom du terme = « Prénom Nom », description = bio)
 *   les termes existants « Nom Prénom » peuvent être renommés en « Prénom Nom » (slug inchangé)
 * → rattachement des termes au jardin
 * → sf_directory_artist_name_override (nom du collectif / duo) et
 *   sf_directory_artist_bio_override (partie de bio commune, non attribuable)
 *
 * Interface : Outils › Migration artistes (administrateurs uniquement).
 * Deux modes : « Essai » (aucune écriture) et « Lancement ».
 * Les champs d'origine ne sont jamais modifiés.
 *
 * Usage unique : retirer ce fichier (et son require) une fois la migration validée.
 *
 * @since 1.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Wa_AetJ_Artist_Migration {

	const POST_TYPE          = 'directory';
	const TAXONOMY           = 'directory-artist';
	const META_NAME          = 'sf_directory_artist_name';
	const META_BIO           = 'sf_directory_artist_bio';
	const META_NAME_OVERRIDE = 'sf_directory_artist_name_override';
	const META_BIO_OVERRIDE  = 'sf_directory_artist_bio_override';
	const DONE_FLAG          = '_wa_aetj_artist_migrated';
	const PAGE_SLUG          = 'wa-aetj-artist-migration';

	/** Distance de Levenshtein maximale tolérée (sur l'ensemble du nom) pour une correspondance approximative. */
	const FUZZY_MAX_DISTANCE = 2;

	/** Mots qui signalent un collectif / une structure plutôt qu'une personne. */
	const COLLECTIVE_WORDS = array(
		'collectif', 'collective', 'atelier', 'ateliers', 'agence', 'studio', 'association', 'asso',
		'compagnie', 'cie', 'groupe', 'group', 'duo', 'trio', 'bureau', 'equipe', 'ensemble',
		'lab', 'laboratoire', 'ecole', 'lycee', 'college', 'sarl', 'sas', 'scop', 'les',
	);

	/** Début de paragraphe qui parle du groupe, pas d'un artiste en particulier. */
	const SHARED_PARAGRAPH_START = '/^(ils|elles|ensemble|le duo|le collectif|les deux|leur|leurs|ce duo|ce collectif)\b/u';

	private $write        = false;
	private $accept_fuzzy = false;
	private $force        = false;
	private $rename       = false;
	private $rename_all   = false;
	private $renamed      = array(); // term_id => true
	private $touched      = array(); // termes vus dans un jardin
	private $created      = array(); // termes créés pendant ce traitement (déjà en « Prénom Nom »)
	private $terms        = array(); // id => array( id, name, key, tokens, description, virtual )
	private $virtual_id   = -1;
	private $overrides    = array( 'posts' => array(), 'aliases' => array() );
	private $stats        = array();

	/* =====================================================================
	 * Bootstrap / admin
	 * ===================================================================== */

	public static function init() {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ) );
	}

	public static function register_page() {
		add_management_page(
			'Migration artistes',
			'Migration artistes',
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Accès refusé.' );
		}

		$result = null;
		$posted = isset( $_POST['wa_aetj_migration_mode'] );

		if ( $posted ) {
			check_admin_referer( 'wa_aetj_artist_migration' );

			$mode = sanitize_key( wp_unslash( $_POST['wa_aetj_migration_mode'] ) );
			$opts = array(
				'write'        => ( 'run' === $mode ),
				'accept_fuzzy' => ! empty( $_POST['accept_fuzzy'] ),
				'force'        => ! empty( $_POST['force'] ),
				'rename'       => ! empty( $_POST['rename'] ),
				'rename_all'   => ! empty( $_POST['rename_all'] ),
				'post_id'      => isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0,
				'limit'        => isset( $_POST['limit'] ) ? absint( $_POST['limit'] ) : 0,
			);

			if ( $opts['write'] && empty( $_POST['backup_done'] ) ) {
				echo '<div class="notice notice-error"><p>Coche « J\'ai fait une sauvegarde de la base » pour lancer la migration.</p></div>';
			} else {
				$migration = new self();
				$result    = $migration->process( $opts );
			}
		}

		$v = function ( $key, $default = '' ) {
			return isset( $_POST[ $key ] ) ? esc_attr( wp_unslash( $_POST[ $key ] ) ) : $default;
		};
		?>
		<div class="wrap">
			<h1>Migration artistes</h1>
			<p>
				Copie <code><?php echo esc_html( self::META_NAME ); ?></code> et <code><?php echo esc_html( self::META_BIO ); ?></code>
				des jardins vers la taxonomie <code><?php echo esc_html( self::TAXONOMY ); ?></code>, puis rattache les artistes à chaque jardin.
				Les champs d'origine ne sont pas modifiés.
			</p>

			<form method="post" style="background:#fff;border:1px solid #ccd0d4;padding:12px 16px;max-width:900px;">
				<?php wp_nonce_field( 'wa_aetj_artist_migration' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Jardin unique (ID)</th>
						<td><input type="number" name="post_id" value="<?php echo $v( 'post_id' ); ?>" class="small-text"> <span class="description">Vide = tous les jardins.</span></td>
					</tr>
					<tr>
						<th scope="row">Limiter à</th>
						<td><input type="number" name="limit" value="<?php echo $v( 'limit' ); ?>" class="small-text"> jardins <span class="description">Vide = pas de limite.</span></td>
					</tr>
					<tr>
						<th scope="row">Options</th>
						<td>
							<label><input type="checkbox" name="accept_fuzzy" value="1" <?php checked( ! empty( $_POST['accept_fuzzy'] ) ); ?>> Accepter les correspondances approximatives (fautes de frappe légères)</label><br>
							<label><input type="checkbox" name="rename" value="1" <?php checked( ! $posted || ! empty( $_POST['rename'] ) ); ?>> Renommer les termes existants rattachés en « Prénom Nom » (ordre pris sur la fiche jardin, slug inchangé)</label><br>
							<label><input type="checkbox" name="rename_all" value="1" <?php checked( ! empty( $_POST['rename_all'] ) ); ?>> Renommer aussi les termes sans jardin à migrer (règle : dernier mot = prénom)</label><br>
							<label><input type="checkbox" name="force" value="1" <?php checked( ! empty( $_POST['force'] ) ); ?>> Retraiter les jardins déjà migrés</label><br>
							<label><input type="checkbox" name="backup_done" value="1"> J'ai fait une sauvegarde de la base (obligatoire pour le lancement)</label>
						</td>
					</tr>
				</table>
				<p>
					<button type="submit" name="wa_aetj_migration_mode" value="dry" class="button button-secondary">Essai (aucune écriture)</button>
					<button type="submit" name="wa_aetj_migration_mode" value="run" class="button button-primary" onclick="return confirm('Lancer la migration ? Les termes seront créés et rattachés.');">Lancement</button>
				</p>
			</form>

			<?php
			if ( $result ) {
				self::render_result( $result );
			}
			?>
		</div>
		<?php
	}

	private static function render_result( $result ) {
		$s = $result['stats'];
		$mode_label = $result['write'] ? 'LANCEMENT — modifications écrites' : 'ESSAI — aucune modification écrite';
		$colors = array(
			'ok'       => '#e7f7ed',
			'warning'  => '#fff8e5',
			'review'   => '#fde8e8',
			'skipped'  => '#f0f0f1',
		);
		$labels = array(
			'ok'      => 'OK',
			'warning' => 'OK (avertissement)',
			'review'  => 'À vérifier — non traité',
			'skipped' => 'Ignoré',
		);
		?>
		<h2 style="margin-top:2em;"><?php echo esc_html( $mode_label ); ?></h2>
		<ul style="list-style:disc;margin-left:2em;">
			<li>Jardins analysés : <strong><?php echo (int) $s['posts']; ?></strong> — OK : <?php echo (int) $s['ok']; ?>, avec avertissement : <?php echo (int) $s['warning']; ?>, à vérifier : <?php echo (int) $s['review']; ?>, ignorés : <?php echo (int) $s['skipped']; ?></li>
			<li>Termes existants rattachés : <?php echo (int) $s['terms_matched']; ?> (dont approximatifs : <?php echo (int) $s['terms_fuzzy']; ?>)</li>
			<li>Termes créés : <?php echo (int) $s['terms_created']; ?> — renommés en « Prénom Nom » : <?php echo (int) $s['terms_renamed']; ?></li>
			<li>Descriptions (bios) renseignées : <?php echo (int) $s['descriptions']; ?> — conservées car déjà remplies : <?php echo (int) $s['descriptions_kept']; ?></li>
			<li>Champs override renseignés : nom <?php echo (int) $s['name_overrides']; ?>, bio <?php echo (int) $s['bio_overrides']; ?></li>
		</ul>
		<?php if ( ! empty( $result['csv_url'] ) ) : ?>
			<p><a class="button" href="<?php echo esc_url( $result['csv_url'] ); ?>">Télécharger le rapport CSV</a>
			<?php if ( ! empty( $result['log_path'] ) ) : ?>
				<span class="description">Journal détaillé : <code><?php echo esc_html( $result['log_path'] ); ?></code></span>
			<?php endif; ?></p>
		<?php endif; ?>

		<table class="widefat striped" style="margin-top:1em;">
			<thead>
				<tr>
					<th style="width:18%;">Jardin</th>
					<th style="width:16%;">Valeur d'origine</th>
					<th>Artistes → termes</th>
					<th style="width:16%;">Overrides</th>
					<th style="width:12%;">Statut</th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $result['rows'] as $row ) : ?>
				<tr style="background:<?php echo esc_attr( $colors[ $row['status'] ] ); ?>;">
					<td>
						<a href="<?php echo esc_url( get_edit_post_link( $row['post_id'] ) ); ?>" target="_blank">#<?php echo (int) $row['post_id']; ?></a>
						<?php echo esc_html( $row['title'] ); ?>
					</td>
					<td><?php echo esc_html( $row['raw_name'] ); ?></td>
					<td>
						<?php foreach ( $row['artists'] as $a ) : ?>
							<div style="margin-bottom:4px;">
								<?php echo esc_html( $a['source'] ); ?> → <strong><?php echo esc_html( $a['term_name'] ); ?></strong>
								<em>(<?php echo esc_html( $a['match_label'] ); ?>)</em>
								<?php if ( ! empty( $a['rename_to'] ) ) : ?> → renommé <strong><?php echo esc_html( $a['rename_to'] ); ?></strong><?php endif; ?><br>
								<small>Bio : <?php echo esc_html( $a['bio_action'] ); ?><?php if ( ! empty( $a['bio_excerpt'] ) ) : ?> — « <?php echo esc_html( $a['bio_excerpt'] ); ?> »<?php endif; ?></small>
							</div>
						<?php endforeach; ?>
						<?php foreach ( $row['notes'] as $n ) : ?>
							<div style="color:#8a2424;"><small>• <?php echo esc_html( $n ); ?></small></div>
						<?php endforeach; ?>
					</td>
					<td>
						<?php if ( '' !== $row['name_override'] ) : ?><small>Nom : <?php echo esc_html( $row['name_override'] ); ?></small><br><?php endif; ?>
						<?php if ( '' !== $row['bio_override'] ) : ?><small>Bio : « <?php echo esc_html( self::excerpt( $row['bio_override'] ) ); ?> »</small><?php endif; ?>
					</td>
					<td><?php echo esc_html( $labels[ $row['status'] ] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( ! empty( $result['renamed'] ) ) : ?>
			<h3>Termes sans jardin à migrer, renommés (dernier mot = prénom)</h3>
			<table class="widefat striped" style="max-width:700px;">
				<thead><tr><th>ID</th><th>Avant</th><th>Après</th></tr></thead>
				<tbody>
				<?php foreach ( $result['renamed'] as $r ) : ?>
					<tr><td>#<?php echo (int) $r['id']; ?></td><td><?php echo esc_html( $r['from'] ); ?></td><td><strong><?php echo esc_html( $r['to'] ); ?></strong></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}

	/* =====================================================================
	 * Traitement
	 * ===================================================================== */

	public function process( $opts ) {
		$this->write        = ! empty( $opts['write'] );
		$this->accept_fuzzy = ! empty( $opts['accept_fuzzy'] );
		$this->force        = ! empty( $opts['force'] );
		$this->rename       = ! empty( $opts['rename'] );
		$this->rename_all   = ! empty( $opts['rename_all'] );
		$this->stats        = array_fill_keys(
			array( 'posts', 'ok', 'warning', 'review', 'skipped', 'terms_matched', 'terms_fuzzy', 'terms_created', 'terms_renamed', 'descriptions', 'descriptions_kept', 'name_overrides', 'bio_overrides' ),
			0
		);

		$this->load_overrides();
		$this->load_terms();

		$args = array(
			'post_type'      => self::POST_TYPE,
			'post_status'    => 'any',
			'posts_per_page' => ! empty( $opts['limit'] ) ? (int) $opts['limit'] : -1,
			'fields'         => 'ids',
			'orderby'        => 'date',
			'order'          => 'DESC', // le plus récent d'abord : sa bio est prioritaire pour remplir une description vide
			'no_found_rows'  => true,
			'meta_query'     => array(
				array(
					'key'     => self::META_NAME,
					'value'   => '',
					'compare' => '!=',
				),
			),
		);
		if ( ! empty( $opts['post_id'] ) ) {
			$args['post__in'] = array( (int) $opts['post_id'] );
		}
		$post_ids = get_posts( $args );

		if ( $this->write ) {
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 0 );
			}
			wp_defer_term_counting( true );
		}

		$rows = array();
		foreach ( $post_ids as $post_id ) {
			$row    = $this->process_post( (int) $post_id );
			$rows[] = $row;
			$this->stats['posts']++;
			$this->stats[ $row['status'] ]++;
		}

		$renamed_terms = $this->rename_all ? $this->rename_remaining_terms() : array();

		if ( $this->write ) {
			wp_defer_term_counting( false );
		}

		$files = $this->save_report( $rows, $renamed_terms );

		return array(
			'write'    => $this->write,
			'stats'    => $this->stats,
			'rows'     => $rows,
			'renamed'  => $renamed_terms,
			'csv_url'  => $files['csv_url'],
			'log_path' => $files['log_path'],
		);
	}

	private function process_post( $post_id ) {
		$raw_name = (string) get_post_meta( $post_id, self::META_NAME, true );
		$raw_bio  = (string) get_post_meta( $post_id, self::META_BIO, true );
		$ovr      = isset( $this->overrides['posts'][ $post_id ] ) ? $this->overrides['posts'][ $post_id ] : array();

		$row = array(
			'post_id'       => $post_id,
			'title'         => wp_strip_all_tags( get_the_title( $post_id ) ),
			'raw_name'      => self::clean_text( self::lang_text( $raw_name ) ),
			'artists'       => array(),
			'name_override' => '',
			'bio_override'  => '',
			'notes'         => array(),
			'status'        => 'ok',
			'changes'       => array(),
		);

		if ( ! empty( $ovr['skip'] ) ) {
			$row['status']  = 'skipped';
			$row['notes'][] = 'Ignoré via le fichier d\'overrides.';
			return $row;
		}
		if ( ! $this->force && get_post_meta( $post_id, self::DONE_FLAG, true ) ) {
			$row['status']  = 'skipped';
			$row['notes'][] = 'Déjà migré (cocher « Retraiter » pour forcer).';
			return $row;
		}

		// 1. Noms
		if ( ! empty( $ovr['artists'] ) ) {
			$parsed = array(
				'collective' => isset( $ovr['collective'] ) ? $ovr['collective'] : null,
				'names'      => array_values( (array) $ovr['artists'] ),
				'warnings'   => array(),
				'as_is'      => true,
			);
		} else {
			$parsed          = self::parse_names( $raw_name );
			$parsed['as_is'] = false;
			if ( isset( $ovr['collective'] ) ) {
				$parsed['collective'] = $ovr['collective'];
			}
		}
		$row['notes'] = array_merge( $row['notes'], $parsed['warnings'] );

		if ( empty( $parsed['names'] ) && empty( $ovr['term_ids'] ) ) {
			$row['status']  = 'review';
			$row['notes'][] = 'Aucun nom d\'artiste exploitable : collectif sans membres listés ? Renseigner les membres dans le fichier d\'overrides.';
			return $row;
		}

		// 2. Correspondance avec les termes
		$attached     = wp_get_object_terms( $post_id, self::TAXONOMY, array( 'fields' => 'ids' ) );
		$attached     = is_wp_error( $attached ) ? array() : array_map( 'intval', $attached );
		$artists      = array();
		$blocking     = false;
		$has_warnings = ! empty( $parsed['warnings'] );

		if ( ! empty( $ovr['term_ids'] ) ) {
			foreach ( (array) $ovr['term_ids'] as $tid ) {
				$tid = (int) $tid;
				if ( ! isset( $this->terms[ $tid ] ) ) {
					$row['notes'][] = "Terme #$tid introuvable (override).";
					$blocking       = true;
					continue;
				}
				$artists[] = array(
					'source'      => $this->terms[ $tid ]['name'],
					'term_id'     => $tid,
					'term_name'   => $this->terms[ $tid ]['name'],
					'match'       => 'exact',
					'match_label' => "terme #$tid imposé",
				);
			}
		}

		foreach ( $parsed['names'] as $source ) {
			$alias = $this->alias_for( $source );
			$m     = $this->find_term( null !== $alias ? $alias : $source, $attached );

			$artist = array(
				'source'      => $source,
				'term_id'     => null,
				'term_name'   => '',
				'match'       => $m['type'],
				'match_label' => '',
			);

			if ( 'exact' === $m['type'] ) {
				$artist['term_id']     = $m['term']['id'];
				$artist['term_name']   = $m['term']['name'];
				$artist['match_label'] = ( $m['term']['virtual'] ? 'créé plus haut dans ce traitement' : 'existant #' . $m['term']['id'] ) . ( null !== $alias ? ', via alias' : '' );
			} elseif ( 'fuzzy' === $m['type'] ) {
				$artist['term_id']     = $m['term']['id'];
				$artist['term_name']   = $m['term']['name'];
				$artist['match_label'] = 'approximatif, écart ' . $m['distance'] . ( $m['term']['virtual'] ? ', créé plus haut' : ', existant #' . $m['term']['id'] );
				if ( ! $this->accept_fuzzy ) {
					$blocking       = true;
					$row['notes'][] = "« $source » ressemble à « {$m['term']['name']} » : cocher « Accepter les correspondances approximatives » ou ajouter un alias.";
				} else {
					$has_warnings = true;
				}
			} elseif ( 'ambiguous' === $m['type'] ) {
				$blocking              = true;
				$artist['term_name']   = '?';
				$artist['match_label'] = 'ambigu';
				$row['notes'][]        = "« $source » correspond à plusieurs termes : " . implode( ', ', $m['candidates'] ) . '. Préciser via un alias.';
			} else {
				if ( $parsed['as_is'] || null !== $alias ) {
					$fmt = array( 'name' => null !== $alias ? $alias : $source, 'warning' => null );
				} else {
					$fmt = self::format_term_name( $source );
				}
				$artist['term_name']   = $fmt['name'];
				$artist['match_label'] = 'à créer';
				if ( $fmt['warning'] ) {
					$row['notes'][] = $fmt['warning'];
					$has_warnings   = true;
				}
			}
			$artists[] = $artist;
		}

		// 2b. Renommage « Nom Prénom » → « Prénom Nom » des termes existants
		if ( $this->rename ) {
			foreach ( $artists as &$artist ) {
				$artist['rename_to'] = '';
				if ( null === $artist['term_id'] || ! isset( $this->terms[ $artist['term_id'] ] ) || ! empty( $this->renamed[ $artist['term_id'] ] ) || ! empty( $this->created[ $artist['term_id'] ] ) || $this->terms[ $artist['term_id'] ]['virtual'] ) {
					continue;
				}
				$r = self::reorder_term_name( $this->terms[ $artist['term_id'] ]['name'], $artist['source'] );
				if ( $r['name'] !== $this->terms[ $artist['term_id'] ]['name'] ) {
					$artist['rename_to'] = $r['name'];
					if ( 'convention' === $r['method'] ) {
						$row['notes'][] = "Ordre de « {$this->terms[ $artist['term_id'] ]['name']} » déduit (dernier mot = prénom) → « {$r['name']} ».";
						$has_warnings   = true;
					}
				}
			}
			unset( $artist );
		}

		// 3. Bio
		$split = self::split_bio( $raw_bio, wp_list_pluck( $artists, 'source' ) );
		foreach ( $artists as $i => &$artist ) {
			$bio                   = isset( $split['per_artist'][ $i ] ) ? $split['per_artist'][ $i ] : '';
			$artist['bio']         = $bio;
			$artist['bio_excerpt'] = self::excerpt( $bio );
			$artist['bio_target']  = false;

			if ( '' === trim( $bio ) ) {
				$artist['bio_action'] = 'aucune bio attribuée';
				continue;
			}
			$current = null !== $artist['term_id'] && isset( $this->terms[ $artist['term_id'] ] ) ? $this->terms[ $artist['term_id'] ]['description'] : '';
			if ( '' === trim( wp_strip_all_tags( $current ) ) ) {
				$artist['bio_action'] = 'description renseignée';
				$artist['bio_target'] = true;
			} elseif ( self::same_text( $current, $bio ) ) {
				$artist['bio_action'] = 'description déjà identique';
			} else {
				$artist['bio_action'] = 'description existante conservée (différente)';
				$has_warnings         = true;
			}
		}
		unset( $artist );
		if ( ! empty( $split['notes'] ) ) {
			$row['notes'] = array_merge( $row['notes'], $split['notes'] );
		}

		// 4. Overrides
		$existing_name_ovr = (string) get_post_meta( $post_id, self::META_NAME_OVERRIDE, true );
		$existing_bio_ovr  = (string) get_post_meta( $post_id, self::META_BIO_OVERRIDE, true );

		$name_ovr = '';
		if ( ! empty( $parsed['collective'] ) ) {
			$name_ovr = $parsed['collective'];
		} elseif ( count( $artists ) > 1 ) {
			$name_ovr = $row['raw_name']; // duo / groupe sans nom : on garde l'affichage d'origine
		}
		if ( '' !== $name_ovr ) {
			if ( '' === trim( $existing_name_ovr ) ) {
				$row['name_override'] = $name_ovr;
			} else {
				$row['notes'][] = 'Override nom déjà rempli, conservé : « ' . $existing_name_ovr . ' ».';
			}
		}
		if ( '' !== trim( $split['shared'] ) ) {
			if ( '' === trim( wp_strip_all_tags( $existing_bio_ovr ) ) ) {
				$row['bio_override'] = $split['shared'];
			} else {
				$row['notes'][] = 'Override bio déjà rempli, conservé.';
			}
		}

		$row['artists'] = $artists;

		if ( $blocking ) {
			$row['status'] = 'review';
			return $row;
		}
		if ( $has_warnings ) {
			$row['status'] = 'warning';
		}

		// 5. Application (réelle ou simulée)
		$this->apply( $row );

		return $row;
	}

	/**
	 * Applique les changements d'un jardin. En mode essai, met seulement à jour l'état en mémoire
	 * pour que les jardins suivants voient les termes « créés ».
	 */
	private function apply( &$row ) {
		$term_ids = array();

		foreach ( $row['artists'] as &$a ) {
			if ( null === $a['term_id'] ) {
				$desc = $a['bio_target'] ? $a['bio'] : '';
				if ( $this->write ) {
					$res = wp_insert_term( $a['term_name'], self::TAXONOMY, array( 'description' => $desc ) );
					if ( is_wp_error( $res ) ) {
						$existing = $res->get_error_data( 'term_exists' );
						if ( $existing ) {
							$a['term_id']   = (int) $existing;
							$row['notes'][] = "Terme « {$a['term_name']} » déjà présent (#{$existing}), réutilisé.";
						} else {
							$row['notes'][] = "Erreur création « {$a['term_name']} » : " . $res->get_error_message();
							$row['status']  = 'review';
							continue;
						}
					} else {
						$a['term_id'] = (int) $res['term_id'];
					}
				} else {
					$a['term_id'] = $this->virtual_id--;
				}
				$this->register_term( $a['term_id'], $a['term_name'], $desc, ! $this->write );
				$this->created[ $a['term_id'] ] = true;
				$this->stats['terms_created']++;
				$row['changes'][] = array( 'action' => 'term_created', 'term_id' => $a['term_id'], 'name' => $a['term_name'] );
				if ( '' !== $desc ) {
					$this->stats['descriptions']++;
				}
			} else {
				$this->stats['terms_matched']++;
				if ( ! empty( $a['rename_to'] ) && empty( $this->renamed[ $a['term_id'] ] ) ) {
					if ( $this->write ) {
						$res = wp_update_term( $a['term_id'], self::TAXONOMY, array( 'name' => $a['rename_to'] ) );
						if ( is_wp_error( $res ) ) {
							$row['notes'][] = 'Erreur renommage : ' . $res->get_error_message();
						}
					}
					$row['changes'][]                       = array( 'action' => 'term_renamed', 'term_id' => $a['term_id'], 'from' => $this->terms[ $a['term_id'] ]['name'], 'to' => $a['rename_to'] );
					$this->terms[ $a['term_id'] ]['name']   = $a['rename_to'];
					$this->renamed[ $a['term_id'] ]         = true;
					$this->stats['terms_renamed']++;
				}
				if ( 'fuzzy' === $a['match'] ) {
					$this->stats['terms_fuzzy']++;
				}
				if ( $a['bio_target'] ) {
					if ( $this->write && $a['term_id'] > 0 ) {
						$res = wp_update_term( $a['term_id'], self::TAXONOMY, array( 'description' => $a['bio'] ) );
						if ( is_wp_error( $res ) ) {
							$row['notes'][] = 'Erreur description : ' . $res->get_error_message();
							continue;
						}
					}
					$this->terms[ $a['term_id'] ]['description'] = $a['bio'];
					$this->stats['descriptions']++;
					$row['changes'][] = array( 'action' => 'description_set', 'term_id' => $a['term_id'] );
				} elseif ( 'description existante conservée (différente)' === $a['bio_action'] ) {
					$this->stats['descriptions_kept']++;
				}
			}
			$term_ids[] = (int) $a['term_id'];
			$this->touched[ (int) $a['term_id'] ] = true;
		}
		unset( $a );

		$post_id = $row['post_id'];

		if ( $this->write ) {
			$real_ids = array_values( array_filter( $term_ids, function ( $id ) { return $id > 0; } ) );
			if ( $real_ids ) {
				$res = wp_set_object_terms( $post_id, $real_ids, self::TAXONOMY, true ); // true = ajoute sans retirer l'existant
				if ( is_wp_error( $res ) ) {
					$row['notes'][] = 'Erreur rattachement : ' . $res->get_error_message();
					$row['status']  = 'review';
					return;
				}
			}
			if ( '' !== $row['name_override'] ) {
				update_post_meta( $post_id, self::META_NAME_OVERRIDE, $row['name_override'] );
			}
			if ( '' !== $row['bio_override'] ) {
				update_post_meta( $post_id, self::META_BIO_OVERRIDE, $row['bio_override'] );
			}
			update_post_meta( $post_id, self::DONE_FLAG, current_time( 'mysql' ) );
		}

		$row['changes'][] = array( 'action' => 'terms_attached', 'term_ids' => $term_ids );
		if ( '' !== $row['name_override'] ) {
			$this->stats['name_overrides']++;
		}
		if ( '' !== $row['bio_override'] ) {
			$this->stats['bio_overrides']++;
		}
	}

	/* =====================================================================
	 * Termes
	 * ===================================================================== */

	private function load_terms() {
		$terms = get_terms(
			array(
				'taxonomy'   => self::TAXONOMY,
				'hide_empty' => false,
			)
		);
		if ( is_wp_error( $terms ) ) {
			return;
		}
		foreach ( $terms as $t ) {
			$this->register_term( (int) $t->term_id, $t->name, $t->description, false );
		}
	}

	private function register_term( $id, $name, $description, $virtual ) {
		$name                = html_entity_decode( $name, ENT_QUOTES, 'UTF-8' );
		$this->terms[ $id ] = array(
			'id'          => $id,
			'name'        => $name,
			'key'         => self::name_key( $name ),
			'tokens'      => self::name_tokens( $name ),
			'description' => (string) $description,
			'virtual'     => $virtual,
		);
	}

	/**
	 * Cherche un terme : d'abord exact (ordre des mots, accents, casse, tirets ignorés),
	 * puis approximatif (faute de frappe légère). Les termes déjà rattachés au jardin sont prioritaires.
	 */
	public function find_term( $name, $attached = array() ) {
		return self::match_in( $name, $this->terms, $attached );
	}

	public static function match_in( $name, $terms, $attached = array() ) {
		$key    = self::name_key( $name );
		$tokens = self::name_tokens( $name );

		$exact = array();
		foreach ( $terms as $t ) {
			if ( $t['key'] === $key ) {
				$exact[] = $t;
			}
		}
		if ( $exact ) {
			foreach ( $exact as $t ) {
				if ( in_array( $t['id'], $attached, true ) ) {
					return array( 'type' => 'exact', 'term' => $t, 'distance' => 0 );
				}
			}
			return array( 'type' => 'exact', 'term' => $exact[0], 'distance' => 0 );
		}

		$best = array();
		$min  = PHP_INT_MAX;
		foreach ( $terms as $t ) {
			$d = self::name_distance( $tokens, $t['tokens'] );
			if ( $d < $min ) {
				$min  = $d;
				$best = array( $t );
			} elseif ( $d === $min ) {
				$best[] = $t;
			}
		}

		$len = max( 1, strlen( $key ) );
		if ( $best && $min <= self::FUZZY_MAX_DISTANCE && $min / $len <= 0.2 ) {
			if ( count( $best ) > 1 ) {
				foreach ( $best as $t ) {
					if ( in_array( $t['id'], $attached, true ) ) {
						return array( 'type' => 'fuzzy', 'term' => $t, 'distance' => $min );
					}
				}
				return array( 'type' => 'ambiguous', 'term' => null, 'distance' => $min, 'candidates' => wp_list_pluck( $best, 'name' ) );
			}
			return array( 'type' => 'fuzzy', 'term' => $best[0], 'distance' => $min );
		}

		return array( 'type' => 'none', 'term' => null, 'distance' => null );
	}

	/** Distance entre deux noms, indépendante de l'ordre des mots. */
	public static function name_distance( $a, $b ) {
		if ( ! $a || ! $b ) {
			return PHP_INT_MAX;
		}
		if ( count( $a ) === count( $b ) && count( $a ) <= 4 ) {
			$best = PHP_INT_MAX;
			foreach ( self::permutations( $b ) as $perm ) {
				$d = 0;
				foreach ( $a as $i => $tok ) {
					$td = levenshtein( $tok, $perm[ $i ] );
					// Faute légère par mot : 1 caractère (2 pour les mots longs). « Marc » ≠ « Marie ».
					if ( $td > ( max( strlen( $tok ), strlen( $perm[ $i ] ) ) >= 8 ? 2 : 1 ) ) {
						$d = PHP_INT_MAX;
						break;
					}
					$d += $td;
				}
				$best = min( $best, $d );
			}
			return $best;
		}
		$sa = $a;
		$sb = $b;
		sort( $sa );
		sort( $sb );
		return levenshtein( implode( ' ', $sa ), implode( ' ', $sb ) );
	}

	private static function permutations( $items ) {
		if ( count( $items ) <= 1 ) {
			return array( $items );
		}
		$out = array();
		foreach ( $items as $i => $item ) {
			$rest = $items;
			unset( $rest[ $i ] );
			foreach ( self::permutations( array_values( $rest ) ) as $p ) {
				array_unshift( $p, $item );
				$out[] = $p;
			}
		}
		return $out;
	}

	/* =====================================================================
	 * Analyse des noms (fonctions pures, testables hors WordPress)
	 * ===================================================================== */

	/** Mots normalisés : sans accents, minuscules, tirets/apostrophes = espace. */
	public static function name_tokens( $s ) {
		$s = self::clean_text( self::lang_text( $s ) );
		$s = remove_accents( $s );
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
		$s = preg_replace( '/[^a-z0-9]+/', ' ', $s );
		$t = preg_split( '/\s+/', trim( $s ), -1, PREG_SPLIT_NO_EMPTY );
		return $t ? $t : array();
	}

	/** Clé de comparaison exacte : mots triés (l'ordre Prénom/Nom n'a plus d'importance). */
	public static function name_key( $s ) {
		$t = self::name_tokens( $s );
		sort( $t );
		return implode( ' ', $t );
	}

	/**
	 * Découpe la valeur du champ nom.
	 * Gère : « A & B », « A, B & C », « A et B », « Collectif X (A, B) », « Collectif X : A, B », « Collectif X ».
	 *
	 * @return array( 'collective' => ?string, 'names' => string[], 'warnings' => string[] )
	 */
	public static function parse_names( $raw ) {
		$out = array( 'collective' => null, 'names' => array(), 'warnings' => array() );

		$s = self::lang_text( $raw );
		$s = preg_replace( '/<br\s*\/?>|<\/p>/i', "\n", $s );
		$s = self::clean_text( $s, true );
		$s = preg_replace( '/\s*\n+\s*/u', ', ', $s );
		$s = trim( $s, " \t,;" );
		if ( '' === $s ) {
			return $out;
		}

		$names_str = $s;

		if ( preg_match( '/^(.+?)\s*\((.+)\)\s*$/u', $s, $m ) ) {
			// « Collectif X (A, B) » ou « A (B) »
			if ( self::has_separator( $m[2] ) || self::looks_collective( $m[1] ) ) {
				$out['collective'] = trim( $m[1] );
				$names_str         = $m[2];
			} else {
				$out['warnings'][] = 'Parenthèse ignorée : « (' . $m[2] . ') ».';
				$names_str         = $m[1];
			}
		} elseif ( preg_match( '/^(.+?)\s*(?::|\s[–—-]\s)\s*(.+)$/u', $s, $m ) && self::looks_collective( $m[1] ) ) {
			// « Collectif X : A, B » ou « Collectif X – A & B »
			$out['collective'] = trim( $m[1] );
			$names_str         = $m[2];
		} elseif ( self::looks_collective( $s ) && ! self::has_separator( $s ) ) {
			// « Collectif X » seul : pas de membres connus
			$out['collective'] = $s;
			return $out;
		}

		$parts = preg_split( '/\s*(?:,|;|\/|\+|&|\bet\b|\band\b)\s*/iu', $names_str, -1, PREG_SPLIT_NO_EMPTY );
		foreach ( $parts as $p ) {
			$p = trim( $p, " \t.-–—" );
			if ( '' === $p || preg_match( '/^etc$/i', $p ) ) {
				continue;
			}
			if ( self::looks_collective( $p ) ) {
				$out['warnings'][] = "« $p » ressemble à un collectif dans la liste des artistes.";
			}
			if ( count( self::name_tokens( $p ) ) < 2 ) {
				$out['warnings'][] = "« $p » : un seul mot (prénom ou nom manquant ?).";
			}
			$out['names'][] = $p;
		}

		return $out;
	}

	private static function has_separator( $s ) {
		return (bool) preg_match( '/,|;|\/|\+|&|\bet\b|\band\b/iu', $s );
	}

	private static function looks_collective( $s ) {
		$t = self::name_tokens( $s );
		return $t && in_array( $t[0], self::COLLECTIVE_WORDS, true );
	}

	/**
	 * Nom d'un nouveau terme : « Prénom Nom », dans l'ordre de la fiche jardin.
	 * Les mots en MAJUSCULES sont remis en casse normale (« Marie DE LA TOUR » → « Marie De La Tour »).
	 */
	public static function format_term_name( $name ) {
		$words = explode( ' ', trim( preg_replace( '/\s+/u', ' ', $name ) ) );
		foreach ( $words as &$w ) {
			$letters = preg_replace( '/[^\p{L}]/u', '', $w );
			if ( mb_strlen( $letters, 'UTF-8' ) > 1 && mb_strtoupper( $letters, 'UTF-8' ) === $letters ) {
				$w = self::title_case( $w );
			}
		}
		unset( $w );
		return array( 'name' => implode( ' ', $words ), 'warning' => null );
	}

	/**
	 * Remet un terme existant dans l'ordre « Prénom Nom ».
	 * 1. Si les mots du terme et de la fiche jardin sont les mêmes (accents/casse ignorés),
	 *    on reprend l'ordre de la fiche en gardant l'orthographe du terme.
	 * 2. Sinon (faute de frappe), convention des termes existants : dernier mot = prénom.
	 *
	 * @return array( 'name' => string, 'method' => 'source'|'convention'|'none' )
	 */
	public static function reorder_term_name( $term_name, $source = '' ) {
		$t_words = explode( ' ', trim( preg_replace( '/\s+/u', ' ', $term_name ) ) );
		if ( count( $t_words ) < 2 ) {
			return array( 'name' => $term_name, 'method' => 'none' );
		}
		if ( '' !== $source ) {
			$s_words = explode( ' ', trim( preg_replace( '/\s+/u', ' ', self::clean_text( $source ) ) ) );
			$t_keys  = array_map( array( __CLASS__, 'word_key' ), $t_words );
			$s_keys  = array_map( array( __CLASS__, 'word_key' ), $s_words );
			// Alignement mot à mot (le plus proche, fautes de frappe comprises) quand le nombre de mots est le même
			if ( count( $t_keys ) === count( $s_keys ) && count( $t_keys ) <= 4 ) {
				$best      = null;
				$best_cost = PHP_INT_MAX;
				foreach ( self::permutations( array_keys( $t_keys ) ) as $perm ) {
					$cost = 0;
					foreach ( $s_keys as $i => $k ) {
						$cost += levenshtein( $k, $t_keys[ $perm[ $i ] ] );
					}
					if ( $cost < $best_cost ) {
						$best_cost = $cost;
						$best      = $perm;
					}
				}
				$out = array();
				foreach ( $best as $idx ) {
					$out[] = $t_words[ $idx ];
				}
				return array( 'name' => implode( ' ', $out ), 'method' => 'source' );
			}
		}
		$first = array_pop( $t_words );
		return array( 'name' => $first . ' ' . implode( ' ', $t_words ), 'method' => 'convention' );
	}

	private static function word_key( $w ) {
		$w = mb_strtolower( remove_accents( $w ), 'UTF-8' );
		return preg_replace( '/[^a-z0-9]/', '', $w );
	}

	/** Renomme (dernier mot = prénom) les termes qu'aucun jardin migré n'a touchés. */
	private function rename_remaining_terms() {
		$out = array();
		foreach ( $this->terms as $id => $t ) {
			if ( $t['virtual'] || ! empty( $this->renamed[ $id ] ) || ! empty( $this->touched[ $id ] ) || ! empty( $this->created[ $id ] ) ) {
				continue;
			}
			$r = self::reorder_term_name( $t['name'] );
			if ( 'none' === $r['method'] || $r['name'] === $t['name'] ) {
				continue;
			}
			if ( $this->write ) {
				$res = wp_update_term( $id, self::TAXONOMY, array( 'name' => $r['name'] ) );
				if ( is_wp_error( $res ) ) {
					continue;
				}
			}
			$out[]                        = array( 'id' => $id, 'from' => $t['name'], 'to' => $r['name'] );
			$this->terms[ $id ]['name']   = $r['name'];
			$this->renamed[ $id ]         = true;
			$this->stats['terms_renamed']++;
		}
		return $out;
	}

	private static function title_case( $w ) {
		$w = mb_strtolower( $w, 'UTF-8' );
		return preg_replace_callback(
			'/(^|[\s\-\'’])(\p{L})/u',
			function ( $m ) {
				return $m[1] . mb_strtoupper( $m[2], 'UTF-8' );
			},
			$w
		);
	}

	/* =====================================================================
	 * Bio
	 * ===================================================================== */

	/**
	 * Répartit la bio entre les artistes, paragraphe par paragraphe.
	 * Un paragraphe qui nomme un seul artiste lui revient ; les paragraphes suivants sans nom
	 * lui reviennent aussi (suite du texte). Ce qui nomme plusieurs artistes, ou parle
	 * du groupe (« Ils… », « Ensemble… »), va dans la bio commune (override).
	 * Gère les balises qTranslate-XT ([:fr]…[:en]…[:]).
	 *
	 * @return array( 'per_artist' => array( index => texte ), 'shared' => texte, 'notes' => string[] )
	 */
	public static function split_bio( $raw_bio, $artist_names ) {
		$result = array( 'per_artist' => array(), 'shared' => '', 'notes' => array() );
		if ( '' === trim( wp_strip_all_tags( (string) $raw_bio ) ) || ! $artist_names ) {
			return $result;
		}

		$langs   = self::lang_blocks( $raw_bio );
		$per     = array(); // [lang][artist] => paragraphes
		$shared  = array(); // [lang] => paragraphes
		$n       = count( $artist_names );
		$tokens  = array();
		foreach ( $artist_names as $i => $name ) {
			$tokens[ $i ] = self::name_tokens( $name );
		}

		foreach ( $langs as $lang => $text ) {
			$paragraphs = self::paragraphs( $text );

			if ( 1 === $n ) {
				$per[ $lang ][0] = $paragraphs;
				continue;
			}

			$current = null;
			foreach ( $paragraphs as $p ) {
				$words = array_slice( self::name_tokens( $p ), 0, 40 );
				$found = array();
				foreach ( $tokens as $i => $tok ) {
					if ( $tok && ! array_diff( $tok, $words ) ) {
						$found[] = $i;
					}
				}
				$starts_shared = (bool) preg_match( self::SHARED_PARAGRAPH_START, mb_strtolower( wp_strip_all_tags( $p ), 'UTF-8' ) );

				if ( 1 === count( $found ) && ! $starts_shared ) {
					$current                        = $found[0];
					$per[ $lang ][ $current ][]     = $p;
				} elseif ( ! $found && null !== $current && ! $starts_shared ) {
					$per[ $lang ][ $current ][]     = $p;
				} else {
					$shared[ $lang ][] = $p;
					$current           = null;
				}
			}
		}

		$multi = ! ( 1 === count( $langs ) && isset( $langs['_'] ) );

		for ( $i = 0; $i < $n; $i++ ) {
			$blocks = array();
			foreach ( $langs as $lang => $unused ) {
				if ( ! empty( $per[ $lang ][ $i ] ) ) {
					$blocks[ $lang ] = implode( "\n\n", $per[ $lang ][ $i ] );
				}
			}
			if ( $blocks ) {
				$result['per_artist'][ $i ] = self::join_langs( $blocks, $multi );
			} elseif ( $n > 1 ) {
				$result['notes'][] = 'Aucun paragraphe de bio attribué à « ' . $artist_names[ $i ] . ' ».';
			}
		}

		$sblocks = array();
		foreach ( $shared as $lang => $ps ) {
			$sblocks[ $lang ] = implode( "\n\n", $ps );
		}
		if ( $sblocks ) {
			$result['shared'] = self::join_langs( $sblocks, $multi );
			if ( ! $result['per_artist'] ) {
				$result['notes'][] = 'Bio non attribuable à un artiste précis : placée dans l\'override bio.';
			}
		}

		return $result;
	}

	private static function paragraphs( $text ) {
		$text  = preg_replace( '/<\/?p[^>]*>|<br\s*\/?>/i', "\n", $text );
		$parts = preg_split( '/\R+/u', $text );
		$out   = array();
		foreach ( $parts as $p ) {
			$p = trim( str_replace( "\xc2\xa0", ' ', $p ) );
			if ( '' !== trim( wp_strip_all_tags( $p ) ) ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/* =====================================================================
	 * qTranslate-XT & texte
	 * ===================================================================== */

	/** Blocs par langue. Sans balise : array( '_' => texte ). */
	public static function lang_blocks( $s ) {
		$s = (string) $s;
		if ( preg_match_all( '/\[:([a-z]{2})\](.*?)(?=\[:[a-z]{2}\]|\[:\]|$)/s', $s, $m, PREG_SET_ORDER ) ) {
			$out = array();
			foreach ( $m as $b ) {
				if ( '' !== trim( $b[2] ) ) {
					$out[ $b[1] ] = $b[2];
				}
			}
			if ( $out ) {
				return $out;
			}
		}
		if ( preg_match_all( '/<!--:([a-z]{2})-->(.*?)<!--:-->/s', $s, $m, PREG_SET_ORDER ) ) {
			$out = array();
			foreach ( $m as $b ) {
				if ( '' !== trim( $b[2] ) ) {
					$out[ $b[1] ] = $b[2];
				}
			}
			if ( $out ) {
				return $out;
			}
		}
		return array( '_' => $s );
	}

	/** Texte français (ou première langue disponible). */
	public static function lang_text( $s ) {
		$b = self::lang_blocks( $s );
		return isset( $b['fr'] ) ? $b['fr'] : reset( $b );
	}

	private static function join_langs( $blocks, $multi ) {
		if ( ! $multi ) {
			return reset( $blocks );
		}
		$s = '';
		foreach ( $blocks as $lang => $text ) {
			$s .= '[:' . $lang . ']' . $text;
		}
		return $s . '[:]';
	}

	public static function clean_text( $s, $keep_newlines = false ) {
		$s = html_entity_decode( wp_strip_all_tags( (string) $s, ! $keep_newlines ), ENT_QUOTES, 'UTF-8' );
		$s = str_replace( "\xc2\xa0", ' ', $s );
		$s = $keep_newlines ? preg_replace( '/[ \t]+/u', ' ', $s ) : preg_replace( '/\s+/u', ' ', $s );
		return trim( $s );
	}

	private static function same_text( $a, $b ) {
		return self::clean_text( self::lang_text( $a ) ) === self::clean_text( self::lang_text( $b ) );
	}

	public static function excerpt( $s, $len = 80 ) {
		$s = self::clean_text( self::lang_text( $s ) );
		return mb_strlen( $s, 'UTF-8' ) > $len ? mb_substr( $s, 0, $len, 'UTF-8' ) . '…' : $s;
	}

	/* =====================================================================
	 * Overrides & rapport
	 * ===================================================================== */

	private function load_overrides() {
		$file = plugin_dir_path( __FILE__ ) . 'migration/artist-migration-overrides.php';
		if ( file_exists( $file ) ) {
			$data = include $file;
			if ( is_array( $data ) ) {
				$this->overrides = wp_parse_args( $data, $this->overrides );
			}
		}
		$aliases = array();
		foreach ( (array) $this->overrides['aliases'] as $from => $to ) {
			$aliases[ self::name_key( $from ) ] = $to;
		}
		$this->overrides['aliases'] = $aliases;
	}

	private function alias_for( $source ) {
		$k = self::name_key( $source );
		return isset( $this->overrides['aliases'][ $k ] ) ? $this->overrides['aliases'][ $k ] : null;
	}

	private function save_report( $rows, $renamed_terms = array() ) {
		$upload = wp_upload_dir();
		$dir    = trailingslashit( $upload['basedir'] ) . 'wa-aetj-migration';
		if ( ! wp_mkdir_p( $dir ) ) {
			return array( 'csv_url' => '', 'log_path' => '' );
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', '<?php // Silence is golden.' );
		}

		$stamp = gmdate( 'Ymd-His' ) . '-' . ( $this->write ? 'run' : 'dry' ) . '-' . wp_generate_password( 6, false );
		$csv   = $dir . "/artistes-$stamp.csv";
		$fh    = fopen( $csv, 'w' );
		fwrite( $fh, "\xEF\xBB\xBF" ); // BOM pour Excel / Numbers
		fputcsv( $fh, array( 'ID jardin', 'Jardin', 'Statut', 'Valeur d\'origine', 'Artiste (source)', 'Terme', 'ID terme', 'Correspondance', 'Bio', 'Override nom', 'Override bio', 'Notes' ), ';' );
		foreach ( $rows as $r ) {
			$artists = $r['artists'] ? $r['artists'] : array( array( 'source' => '', 'term_name' => '', 'term_id' => '', 'match_label' => '', 'bio_action' => '' ) );
			foreach ( $artists as $i => $a ) {
				fputcsv(
					$fh,
					array(
						$r['post_id'],
						$r['title'],
						$r['status'],
						$r['raw_name'],
						$a['source'],
						$a['term_name'],
						isset( $a['term_id'] ) && $a['term_id'] > 0 ? $a['term_id'] : '',
						$a['match_label'],
						$a['bio_action'],
						0 === $i ? $r['name_override'] : '',
						0 === $i ? self::excerpt( $r['bio_override'], 200 ) : '',
						0 === $i ? implode( ' | ', $r['notes'] ) : '',
					),
					';'
				);
			}
		}
		foreach ( $renamed_terms as $r ) {
			fputcsv( $fh, array( '', '', 'renommé', '', '', $r['to'], $r['id'], 'avant : ' . $r['from'], '', '', '', 'Terme sans jardin à migrer' ), ';' );
		}
		fclose( $fh );

		$log_path = '';
		if ( $this->write ) {
			$log_path = $dir . "/artistes-$stamp.json";
			$log      = array();
			foreach ( $rows as $r ) {
				$log[] = array(
					'post_id'       => $r['post_id'],
					'status'        => $r['status'],
					'changes'       => $r['changes'],
					'name_override' => $r['name_override'],
					'bio_override'  => '' !== $r['bio_override'],
				);
			}
			$log[] = array( 'renamed_terms' => $renamed_terms );
			file_put_contents( $log_path, wp_json_encode( $log, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
		}

		return array(
			'csv_url'  => trailingslashit( $upload['baseurl'] ) . 'wa-aetj-migration/' . basename( $csv ),
			'log_path' => $log_path,
		);
	}
}

Wa_AetJ_Artist_Migration::init();
