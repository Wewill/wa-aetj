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
		'lab', 'laboratoire', 'ecole', 'lycee', 'college', 'sarl', 'sas', 'scop', 'les', 'kollektiv',
	);

	/** Mots qui, n'importe où dans le nom, signalent une structure (agence, studio…). */
	const STRUCTURE_WORDS = array(
		'collectif', 'collective', 'kollektiv', 'atelier', 'ateliers', 'agence', 'studio', 'design', 'landscape',
		'landscapes', 'landscaping', 'architects', 'architecture', 'paysage', 'paysages', 'llp', 'ltd', 'consortium',
		'grupa', 'group', 'groupe', 'association', 'compagnie', 'lab',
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
	private $first_names  = array(); // prénoms vus sur les fiches jardins (clé normalisée)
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
							<label><input type="checkbox" name="accept_fuzzy" value="1" <?php checked( ! $posted || ! empty( $_POST['accept_fuzzy'] ) ); ?>> Accepter les correspondances approximatives (fautes de frappe légères)</label><br>
							<label><input type="checkbox" name="rename" value="1" <?php checked( ! $posted || ! empty( $_POST['rename'] ) ); ?>> Renommer les termes existants rattachés en « Prénom Nom » (ordre pris sur la fiche jardin, slug inchangé)</label><br>
							<label><input type="checkbox" name="rename_all" value="1" <?php checked( ! empty( $_POST['rename_all'] ) ); ?>> Renommer aussi les termes sans jardin à migrer (seulement si le prénom est reconnu)</label><br>
							<label><input type="checkbox" name="force" value="1" <?php checked( ! $posted || ! empty( $_POST['force'] ) ); ?>> Retraiter les jardins déjà migrés</label><br>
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
		$s     = $result['stats'];
		$write = $result['write'];
		$status_labels = array(
			'ok'      => 'OK',
			'warning' => 'Avertissement',
			'review'  => 'À vérifier — non traité',
			'skipped' => 'Ignoré',
		);
		$counts = array_count_values( wp_list_pluck( $result['rows'], 'status' ) );
		?>
		<style>
			.wam-bar{position:sticky;top:32px;z-index:10;background:#f0f0f1;padding:10px 0;border-bottom:1px solid #c3c4c7;margin:1em 0}
			.wam-bar button{margin-right:4px}.wam-bar button.is-on{background:#2271b1;color:#fff;border-color:#2271b1}
			.wam-bar input[type=search]{width:260px;margin-left:12px}
			.wam-row{background:#fff;border:1px solid #c3c4c7;border-left:6px solid #c3c4c7;margin:0 0 16px;padding:0}
			.wam-row.st-ok{border-left-color:#00a32a}.wam-row.st-warning{border-left-color:#dba617}.wam-row.st-review{border-left-color:#d63638}.wam-row.st-skipped{border-left-color:#8c8f94}
			.wam-head{display:flex;gap:12px;align-items:center;padding:10px 14px;border-bottom:1px solid #f0f0f1;background:#fafafa}
			.wam-head h3{margin:0;font-size:15px;flex:1}
			.wam-grid{display:grid;grid-template-columns:minmax(280px,1fr) 2fr}
			.wam-col{padding:12px 14px}.wam-col+.wam-col{border-left:1px solid #f0f0f1}
			.wam-col h4{margin:0 0 6px;font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:#646970}
			.wam-text{white-space:pre-wrap;font-size:13px;line-height:1.5;background:#f6f7f7;border:1px solid #e0e0e0;padding:8px 10px;margin:4px 0 10px;max-height:none}
			.wam-text.new{background:#edfaef;border-color:#b8e6bf}.wam-text.old{background:#fcf0f1;border-color:#f1c4c6}.wam-text.empty{color:#8c8f94;font-style:italic}
			.wam-name{font-size:16px;font-weight:600;margin:2px 0 10px}
			.wam-term{border:1px solid #dcdcde;border-radius:3px;padding:8px 10px;margin:0 0 10px}
			.wam-term-title{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-bottom:4px}
			.wam-term-title strong{font-size:14px}
			.wam-b{display:inline-block;font-size:11px;line-height:18px;padding:0 7px;border-radius:9px;background:#dcdcde;color:#1d2327;white-space:nowrap}
			.wam-b.green{background:#00a32a;color:#fff}.wam-b.blue{background:#2271b1;color:#fff}.wam-b.orange{background:#dba617;color:#1d2327}.wam-b.red{background:#d63638;color:#fff}.wam-b.grey{background:#dcdcde}
			.wam-chips span{display:inline-block;background:#f0f0f1;border:1px solid #dcdcde;border-radius:3px;padding:0 6px;margin:0 4px 4px 0;font-size:12px}
			.wam-notes{margin:8px 0 0;padding:8px 10px 8px 26px;background:#fcf9e8;border:1px solid #f0e1a0;font-size:12px}
			.wam-ovr{border-top:1px dashed #dcdcde;margin-top:10px;padding-top:8px}
			.wam-label{font-size:12px;color:#50575e;margin:6px 0 0}
		</style>

		<h2 style="margin-top:2em;"><?php echo $write ? 'LANCEMENT — modifications écrites' : 'ESSAI — aucune modification écrite (ce qui suit est ce qui SERAIT fait)'; ?></h2>
		<ul style="list-style:disc;margin-left:2em;">
			<li>Jardins analysés : <strong><?php echo (int) $s['posts']; ?></strong></li>
			<li>Termes existants rattachés : <?php echo (int) $s['terms_matched']; ?> (dont approximatifs : <?php echo (int) $s['terms_fuzzy']; ?>) — créés : <?php echo (int) $s['terms_created']; ?> — renommés : <?php echo (int) $s['terms_renamed']; ?></li>
			<li>Descriptions écrites : <?php echo (int) $s['descriptions']; ?> — conflits (description existante différente, conservée) : <?php echo (int) $s['descriptions_kept']; ?></li>
			<li>Overrides remplis : nom <?php echo (int) $s['name_overrides']; ?>, bio <?php echo (int) $s['bio_overrides']; ?></li>
		</ul>
		<?php if ( ! empty( $result['csv_url'] ) ) : ?>
			<p><a class="button" href="<?php echo esc_url( $result['csv_url'] ); ?>">Télécharger le rapport CSV</a>
			<?php if ( ! empty( $result['log_path'] ) ) : ?> <span class="description">Journal : <code><?php echo esc_html( $result['log_path'] ); ?></code></span><?php endif; ?></p>
		<?php endif; ?>

		<div class="wam-bar">
			<button type="button" class="button is-on" data-f="all">Tous (<?php echo count( $result['rows'] ); ?>)</button>
			<?php foreach ( $status_labels as $k => $l ) : ?>
				<button type="button" class="button" data-f="<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $l ); ?> (<?php echo (int) ( isset( $counts[ $k ] ) ? $counts[ $k ] : 0 ); ?>)</button>
			<?php endforeach; ?>
			<button type="button" class="button" data-f="conflict">Conflits de description</button>
			<input type="search" id="wam-q" placeholder="Rechercher (nom, jardin, ID…)">
		</div>

		<div id="wam-rows">
		<?php foreach ( $result['rows'] as $row ) : ?>
			<?php
			$has_conflict = false;
			foreach ( $row['artists'] as $a ) {
				if ( false !== strpos( $a['bio_action'], 'conservée' ) || false !== strpos( $a['bio_action'], 'remplacée' ) ) {
					$has_conflict = true;
				}
			}
			$haystack = mb_strtolower( $row['post_id'] . ' ' . $row['title'] . ' ' . $row['raw_name'] . ' ' . implode( ' ', wp_list_pluck( $row['artists'], 'term_name' ) ), 'UTF-8' );
			?>
			<div class="wam-row st-<?php echo esc_attr( $row['status'] ); ?>" data-status="<?php echo esc_attr( $row['status'] ); ?>" data-conflict="<?php echo $has_conflict ? '1' : '0'; ?>" data-q="<?php echo esc_attr( $haystack ); ?>">
				<div class="wam-head">
					<h3>#<?php echo (int) $row['post_id']; ?> — <?php echo esc_html( $row['title'] ); ?></h3>
					<?php self::badge( $status_labels[ $row['status'] ], array( 'ok' => 'green', 'warning' => 'orange', 'review' => 'red', 'skipped' => 'grey' )[ $row['status'] ] ); ?>
					<a href="<?php echo esc_url( get_edit_post_link( $row['post_id'] ) ); ?>" target="_blank">Modifier</a>
					<a href="<?php echo esc_url( get_permalink( $row['post_id'] ) ); ?>" target="_blank">Voir</a>
				</div>
				<div class="wam-grid">
					<div class="wam-col">
						<h4>Source — champs du jardin</h4>
						<div class="wam-label">sf_directory_artist_name</div>
						<div class="wam-name"><?php echo esc_html( $row['raw_name_full'] ); ?></div>
						<div class="wam-label">sf_directory_artist_bio</div>
						<?php self::text_block( $row['raw_bio'] ); ?>
						<div class="wam-label">Termes déjà rattachés avant migration</div>
						<div class="wam-chips">
							<?php if ( $row['attached'] ) : ?>
								<?php foreach ( $row['attached'] as $tid => $tname ) : ?><span>#<?php echo (int) $tid; ?> <?php echo esc_html( $tname ); ?></span><?php endforeach; ?>
							<?php else : ?><em class="description">aucun</em><?php endif; ?>
						</div>
					</div>

					<div class="wam-col">
						<h4>Résultat — <?php echo count( $row['artists'] ); ?> terme<?php echo count( $row['artists'] ) > 1 ? 's' : ''; ?> rattaché<?php echo count( $row['artists'] ) > 1 ? 's' : ''; ?></h4>

						<?php if ( ! $row['artists'] ) : ?>
							<p class="description">Aucun changement pour ce jardin.</p>
						<?php endif; ?>

						<?php foreach ( $row['artists'] as $a ) : ?>
							<div class="wam-term">
								<div class="wam-term-title">
									<strong><?php echo esc_html( ! empty( $a['rename_to'] ) ? $a['rename_to'] : $a['term_name'] ); ?></strong>
									<?php
									if ( 'none' === $a['match'] ) {
										self::badge( $write ? 'Terme créé' : 'Terme à créer', 'green' );
									} elseif ( 'fuzzy' === $a['match'] ) {
										self::badge( 'Rapprochement approximatif — ' . str_replace( 'approximatif, ', '', $a['match_label'] ), 'orange' );
									} elseif ( 'ambiguous' === $a['match'] ) {
										self::badge( 'Ambigu', 'red' );
									} else {
										self::badge( $a['match_label'], 'grey' );
									}
									if ( ! empty( $a['rename_to'] ) ) {
										self::badge( ( $write ? 'Renommé' : 'À renommer' ) . ' (actuellement « ' . $a['term_name'] . ' »)', 'blue' );
									}
									if ( isset( $a['term_id'] ) && $a['term_id'] > 0 && isset( $row['attached'][ $a['term_id'] ] ) ) {
										self::badge( 'déjà rattaché', 'grey' );
									}
									?>
								</div>
								<div class="wam-label">Lu sur la fiche jardin : « <?php echo esc_html( $a['source'] ); ?> »</div>

								<?php
								$act = $a['bio_action'];
								if ( 'description renseignée' === $act ) {
									self::badge( $write ? 'Description écrite' : 'Description à écrire', 'green' );
									self::text_block( $a['bio'], 'new' );
								} elseif ( 'description remplacée (override)' === $act ) {
									self::badge( $write ? 'Description remplacée' : 'Description à remplacer', 'orange' );
									echo '<div class="wam-label">Avant</div>';
									self::text_block( $a['current_desc'], 'old' );
									echo '<div class="wam-label">Après</div>';
									self::text_block( $a['bio'], 'new' );
								} elseif ( false !== strpos( $act, 'conservée' ) ) {
									self::badge( 'Conflit : description existante conservée', 'red' );
									echo '<div class="wam-label">Description actuelle (gardée)</div>';
									self::text_block( $a['current_desc'] );
									echo '<div class="wam-label">Bio de ce jardin (non écrite dans le terme → copiée dans l\'override bio)</div>';
									self::text_block( $a['bio'], 'old' );
								} elseif ( 'description déjà identique' === $act ) {
									self::badge( 'Description déjà identique', 'grey' );
								} else {
									self::badge( 'Pas de bio pour ce terme', 'grey' );
									if ( ! empty( $a['current_desc'] ) ) {
										echo '<div class="wam-label">Description actuelle (inchangée)</div>';
										self::text_block( $a['current_desc'] );
									}
								}
								?>
							</div>
						<?php endforeach; ?>

						<div class="wam-ovr">
							<div class="wam-label"><strong>sf_directory_artist_name_override</strong></div>
							<?php self::override_block( $row['name_override'], $row['existing_name_override'], $write, 'review' !== $row['status'] ); ?>
							<div class="wam-label"><strong>sf_directory_artist_bio_override</strong></div>
							<?php self::override_block( $row['bio_override'], $row['existing_bio_override'], $write, 'review' !== $row['status'] ); ?>
						</div>

						<?php if ( $row['notes'] ) : ?>
							<ul class="wam-notes">
								<?php foreach ( $row['notes'] as $n ) : ?><li><?php echo esc_html( $n ); ?></li><?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</div>
				</div>
			</div>
		<?php endforeach; ?>
		</div>

		<?php if ( ! empty( $result['renamed'] ) ) : ?>
			<h3>Termes sans jardin à migrer</h3>
			<table class="widefat striped" style="max-width:700px;">
				<thead><tr><th>ID</th><th>Avant</th><th>Après</th></tr></thead>
				<tbody>
				<?php foreach ( $result['renamed'] as $r ) : ?>
					<tr><td>#<?php echo (int) $r['id']; ?></td><td><?php echo esc_html( $r['from'] ); ?></td><td><?php if ( '' === $r['to'] ) : ?><em style="color:#8a2424;">inchangé — ordre prénom / nom inconnu<?php echo ! empty( $r['error'] ) ? ' (' . esc_html( $r['error'] ) . ')' : ''; ?></em><?php else : ?><strong><?php echo esc_html( $r['to'] ); ?></strong><?php endif; ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<script>
		(function(){
			var f='all', q='', rows=document.querySelectorAll('.wam-row'), btns=document.querySelectorAll('.wam-bar button');
			function apply(){ rows.forEach(function(r){
				var ok = f==='all' || (f==='conflict' ? r.dataset.conflict==='1' : r.dataset.status===f);
				if (ok && q) ok = r.dataset.q.indexOf(q) !== -1;
				r.style.display = ok ? '' : 'none';
			}); }
			btns.forEach(function(b){ b.addEventListener('click', function(){ btns.forEach(function(x){x.classList.remove('is-on');}); b.classList.add('is-on'); f=b.dataset.f; apply(); }); });
			document.getElementById('wam-q').addEventListener('input', function(e){ q=e.target.value.toLowerCase().trim(); apply(); });
		})();
		</script>
		<?php
	}

	private static function badge( $label, $color = 'grey' ) {
		echo '<span class="wam-b ' . esc_attr( $color ) . '">' . esc_html( $label ) . '</span> ';
	}

	/** Texte complet, retours à la ligne conservés (les balises HTML sont affichées telles quelles). */
	private static function text_block( $text, $class = '' ) {
		$text = (string) $text;
		if ( '' === trim( $text ) ) {
			echo '<div class="wam-text empty">vide</div>';
			return;
		}
		echo '<div class="wam-text ' . esc_attr( $class ) . '">' . esc_html( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) ) . '</div>';
	}

	private static function override_block( $new, $existing, $write = false, $applied = true ) {
		if ( '' !== trim( (string) $new ) ) {
			self::badge( ! $applied ? 'Proposé (non appliqué, jardin à vérifier)' : ( $write ? 'Rempli' : 'Sera rempli' ), $applied ? 'green' : 'orange' );
			self::text_block( $new, 'new' );
		} elseif ( '' !== trim( wp_strip_all_tags( (string) $existing ) ) ) {
			self::badge( 'Déjà rempli, conservé', 'grey' );
			self::text_block( $existing );
		} else {
			echo '<div class="wam-text empty">vide — non rempli</div>';
		}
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
		$this->collect_first_names();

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
			'raw_name_full' => $raw_name,
			'raw_bio'       => $raw_bio,
			'attached'      => self::attached_names( $post_id ),
			'existing_name_override' => (string) get_post_meta( $post_id, self::META_NAME_OVERRIDE, true ),
			'existing_bio_override'  => (string) get_post_meta( $post_id, self::META_BIO_OVERRIDE, true ),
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

		// 0. Termes imposés par le fichier d'overrides (cas particuliers)
		if ( ! empty( $ovr['terms'] ) ) {
			return $this->process_explicit( $row, $ovr, $raw_bio );
		}

		// 1. Noms
		if ( ! empty( $ovr['artists'] ) ) {
			$parsed = array(
				'collective' => isset( $ovr['collective'] ) ? $ovr['collective'] : null,
				'names'      => array_values( (array) $ovr['artists'] ),
				'warnings'   => array(),
				'review'     => array(),
				'as_is'      => false, // noms en « Prénom Nom » : mis en forme et renommés comme les autres
			);
		} else {
			$whole = $this->find_term( $row['raw_name'] );
			if ( 'exact' === $whole['type'] && self::has_separator( $row['raw_name'] ) ) {
				// La valeur entière est déjà un terme : « KWY.studio & BALDIOS », « Les Marneurs & Collectif Dallas »
				$parsed = array( 'collective' => null, 'names' => array( $row['raw_name'] ), 'warnings' => array(), 'review' => array(), 'as_is' => true );
			} else {
				$parsed          = self::parse_names( $raw_name );
				$parsed['as_is'] = false;
				if ( empty( $parsed['names'] ) && ! empty( $parsed['collective'] ) && empty( $parsed['review'] ) ) {
					// Collectif sans membres listés : le collectif devient la fiche (nom + bio)
					$parsed['names']      = array( $parsed['collective'] );
					$parsed['collective'] = null;
					$parsed['as_is']      = true;
					$row['notes'][]       = 'Collectif sans membres listés : rattaché comme une fiche artiste.';
				}
			}
			if ( isset( $ovr['collective'] ) ) {
				$parsed['collective'] = $ovr['collective'];
			}
		}
		$row['notes'] = array_merge( $row['notes'], $parsed['warnings'], $parsed['review'] );

		if ( ! empty( $parsed['review'] ) && empty( $ovr['term_ids'] ) ) {
			$row['status']  = 'review';
			$row['notes'][] = 'Structure à préciser dans le fichier d\'overrides (artists / collective).';
			return $row;
		}
		if ( empty( $parsed['names'] ) && empty( $ovr['term_ids'] ) ) {
			$row['status']  = 'review';
			$row['notes'][] = 'Aucun nom d\'artiste exploitable.';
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
				$artist['match_label'] = ( $m['term']['virtual'] ? 'créé plus haut dans ce traitement' : 'existant #' . $m['term']['id'] ) . ( null !== $alias ? ', via alias' : '' ) . ( ! empty( $m['variant'] ) ? ', variante du nom de collectif' : '' );
				if ( ! empty( $m['duplicates'] ) ) {
					$row['notes'][] = 'Doublons de terme pour « ' . $source . ' » : ' . implode( ', ', $m['duplicates'] ) . ' — #' . $m['term']['id'] . ' utilisé.';
					$has_warnings   = true;
				}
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
					$fmt = array( 'name' => self::fix_case( null !== $alias ? $alias : $source ), 'warning' => null );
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

		// 2b. Renommage des termes existants : « Prénom Nom », et casse corrigée (« studio audal » → « Studio Audal »)
		if ( $this->rename ) {
			foreach ( $artists as &$artist ) {
				$artist['rename_to'] = '';
				$tid                 = $artist['term_id'];
				if ( null === $tid || ! isset( $this->terms[ $tid ] ) || ! empty( $this->renamed[ $tid ] ) || ! empty( $this->created[ $tid ] ) || $this->terms[ $tid ]['virtual'] ) {
					continue;
				}
				$tname = $this->terms[ $tid ]['name'];
				if ( $parsed['as_is'] || self::looks_collective( $tname ) || self::looks_collective( $artist['source'] ) ) {
					$r = array( 'name' => self::fix_case( $tname ), 'method' => 'case' );
				} else {
					$r = self::reorder_term_name( $tname, $artist['source'], $this->first_names );
				}
				if ( 'unknown' === $r['method'] ) {
					$row['notes'][] = "Ordre prénom / nom de « $tname » non déterminé : inchangé.";
					$has_warnings   = true;
				} elseif ( $r['name'] !== $tname ) {
					$artist['rename_to'] = $r['name'];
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
			$current                = null !== $artist['term_id'] && isset( $this->terms[ $artist['term_id'] ] ) ? $this->terms[ $artist['term_id'] ]['description'] : '';
			$artist['current_desc'] = $current;

			if ( '' === trim( $bio ) ) {
				$artist['bio_action'] = 'aucune bio attribuée';
				continue;
			}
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
			$name_ovr = $parsed['collective']; // sans collectif, le thème affiche « A, B & C » depuis les termes
		}
		if ( '' !== $name_ovr ) {
			if ( '' === trim( $existing_name_ovr ) ) {
				$row['name_override'] = $name_ovr;
			} else {
				$row['notes'][] = 'Override nom déjà rempli, conservé : « ' . $existing_name_ovr . ' ».';
			}
		}
		// Conflit de bio (le terme a déjà une description différente) : on garde celle du terme
		// et la bio du jardin part dans l'override bio, pour ne rien perdre.
		$bio_ovr   = $split['shared'];
		$conflicts = array();
		foreach ( $artists as $a ) {
			if ( isset( $a['bio_action'] ) && false !== strpos( $a['bio_action'], 'conservée' ) ) {
				$conflicts[] = $a;
			}
		}
		if ( $conflicts ) {
			if ( 1 === count( $artists ) ) {
				$bio_ovr = $raw_bio; // un seul artiste : la bio du jardin telle quelle
			} else {
				$parts = array( $split['shared'] ); // plusieurs : partie commune + partie(s) en conflit
				foreach ( $conflicts as $a ) {
					$parts[] = $a['bio'];
				}
				$bio_ovr = implode( "\n\n", array_filter( $parts, function ( $p ) { return '' !== trim( (string) $p ); } ) );
			}
			$row['notes'][] = 'Conflit de bio avec « ' . implode( ' », « ', wp_list_pluck( $conflicts, 'term_name' ) ) . ' » : description du terme conservée, bio du jardin copiée dans l\'override bio.';
		}
		if ( '' !== trim( $bio_ovr ) ) {
			if ( '' === trim( wp_strip_all_tags( $existing_bio_ovr ) ) ) {
				$row['bio_override'] = $bio_ovr;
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
	 * Jardin réglé à la main : termes (nom + description), override nom et override bio imposés.
	 * true pour un override = reprendre la valeur d'origine du jardin.
	 */
	private function process_explicit( $row, $ovr, $raw_bio ) {
		$post_id  = $row['post_id'];
		$attached = wp_get_object_terms( $post_id, self::TAXONOMY, array( 'fields' => 'ids' ) );
		$attached = is_wp_error( $attached ) ? array() : array_map( 'intval', $attached );

		foreach ( (array) $ovr['terms'] as $t ) {
			$name = trim( is_array( $t ) ? $t['name'] : $t );
			$desc = is_array( $t ) && isset( $t['description'] ) ? trim( $t['description'] ) : '';
			$m    = $this->find_term( $name, $attached );
			$a    = array(
				'source'      => $name,
				'term_id'     => null,
				'term_name'   => $name,
				'match'       => 'none',
				'match_label' => 'à créer',
				'rename_to'   => '',
				'bio'         => $desc,
				'bio_excerpt' => self::excerpt( $desc ),
				'bio_target'  => false,
				'bio_action'  => 'pas de description fournie',
			);
			if ( 'exact' === $m['type'] ) {
				$a['term_id']     = $m['term']['id'];
				$a['term_name']   = $m['term']['name'];
				$a['match']       = 'exact';
				$a['match_label'] = $m['term']['virtual'] ? 'créé plus haut dans ce traitement' : 'existant #' . $m['term']['id'];
			}
			$a['current_desc'] = null !== $a['term_id'] ? $this->terms[ $a['term_id'] ]['description'] : '';
			if ( '' !== $desc ) {
				$current = $a['current_desc'];
				if ( '' !== trim( $current ) && self::same_text( $current, $desc ) ) {
					$a['bio_action'] = 'description déjà identique';
				} else {
					$a['bio_target'] = true;
					$a['bio_action'] = '' === trim( wp_strip_all_tags( $current ) ) ? 'description renseignée' : 'description remplacée (override)';
				}
			}
			$row['artists'][] = $a;
		}
		$row['notes'][] = 'Termes imposés par le fichier d\'overrides.';

		$targets = array(
			'name_override' => array( self::META_NAME_OVERRIDE, $row['raw_name'] ),
			'bio_override'  => array( self::META_BIO_OVERRIDE, $raw_bio ),
		);
		foreach ( $targets as $key => $conf ) {
			if ( ! array_key_exists( $key, $ovr ) ) {
				continue;
			}
			$value = true === $ovr[ $key ] ? $conf[1] : (string) $ovr[ $key ];
			if ( '' === trim( $value ) ) {
				continue;
			}
			$existing = (string) get_post_meta( $post_id, $conf[0], true );
			if ( '' === trim( wp_strip_all_tags( $existing ) ) ) {
				$row[ $key ] = $value;
			} else {
				$row['notes'][] = 'Override déjà rempli, conservé (' . $conf[0] . ').';
			}
		}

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

	/** Termes déjà rattachés au jardin avant migration : array( id => nom ). */
	private static function attached_names( $post_id ) {
		$terms = wp_get_object_terms( $post_id, self::TAXONOMY );
		$out   = array();
		if ( is_wp_error( $terms ) ) {
			return $out;
		}
		foreach ( $terms as $t ) {
			if ( is_object( $t ) ) {
				$out[ (int) $t->term_id ] = html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' );
			}
		}
		return $out;
	}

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
			$dups = array();
			if ( count( $exact ) > 1 ) {
				foreach ( $exact as $t ) {
					$dups[] = '#' . $t['id'] . ' « ' . $t['name'] . ' »';
				}
			}
			foreach ( $exact as $t ) {
				if ( in_array( $t['id'], $attached, true ) ) {
					return array( 'type' => 'exact', 'term' => $t, 'distance' => 0, 'duplicates' => $dups );
				}
			}
			return array( 'type' => 'exact', 'term' => $exact[0], 'distance' => 0, 'duplicates' => $dups );
		}

		// Variante de collectif : « Collectif les Z'Electriks » = « les Z'Electriks »
		$core = self::core_key( $name );
		if ( '' !== $core && self::looks_collective( $name ) ) {
			foreach ( $terms as $t ) {
				if ( self::core_key( $t['name'] ) === $core ) {
					return array( 'type' => 'exact', 'term' => $t, 'distance' => 0, 'duplicates' => array(), 'variant' => true );
				}
			}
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

	/** Clé sans les mots génériques (collectif, le, la, les…), pour rapprocher les variantes d'un collectif. */
	public static function core_key( $s ) {
		$t = array_diff( self::name_tokens( $s ), array( 'collectif', 'collective', 'kollektiv', 'le', 'la', 'les', 'l', 'the' ) );
		sort( $t );
		return implode( ' ', $t );
	}

	/** Clé de comparaison exacte : mots triés (l'ordre Prénom/Nom n'a plus d'importance). */
	public static function name_key( $s ) {
		$t = self::name_tokens( $s );
		sort( $t );
		return implode( ' ', $t );
	}

	/**
	 * Découpe la valeur du champ nom.
	 * Gère : « A & B », « A, B & C », « A et B », « Florentine & Alexandre Lamarche-Ovize » (nom partagé),
	 * « Collectif X (A, B) », « Collectif X : A, B », « Serp - A, B », « A & B - Wagon Landscaping »,
	 * « ChartierDalix | A, B », « Collectif X » seul, « Collectif Plein champs et compagnie ».
	 * Ce qui reste ambigu part en « review » (à préciser dans les overrides).
	 *
	 * @return array( 'collective' => ?string, 'names' => string[], 'warnings' => string[], 'review' => string[] )
	 */
	public static function parse_names( $raw ) {
		$out = array( 'collective' => null, 'names' => array(), 'warnings' => array(), 'review' => array() );

		$s = self::lang_text( $raw );
		$s = preg_replace( '/<br\s*\/?>|<\/p>/i', "\n", $s );
		$s = self::clean_text( $s, true );
		$s = preg_replace( '/\s*\n+\s*/u', ', ', $s );
		$s = trim( $s, " \t,;" );
		if ( '' === $s ) {
			return $out;
		}

		$names_str = $s;

		// Parenthèses
		$n_paren = substr_count( $s, '(' );
		if ( $n_paren > 1 ) {
			$out['review'][] = 'Plusieurs parenthèses dans « ' . $s . ' ».';
			return $out;
		}
		if ( 1 === $n_paren && preg_match( '/^(.+?)\s*\(([^)]+)\)\s*$/u', $s, $m ) ) {
			if ( self::has_separator( $m[2] ) || self::looks_collective( $m[1] ) ) {
				$out['collective'] = trim( $m[1] );
				$names_str         = $m[2];
			} else {
				$out['warnings'][] = 'Parenthèse ignorée : « (' . $m[2] . ') ».';
				$names_str         = $m[1];
			}
		} elseif ( 1 === $n_paren ) {
			$out['warnings'][] = 'Parenthèse retirée dans « ' . $s . ' ».';
			$names_str         = trim( preg_replace( '/\s*\([^)]*\)/u', '', $s ) );
		}

		// Structure « Collectif : membres », « Collectif - membres », « membres - Collectif », « X | membres »
		if ( null === $out['collective'] ) {
			$st = self::split_structure( $names_str );
			if ( isset( $st['review'] ) ) {
				$out['review'][] = $st['review'] . ' (« ' . $s . ' »)';
				return $out;
			}
			if ( $st ) {
				$out['collective'] = $st['collective'];
				$names_str         = $st['members'];
			}
		}

		// Collectif seul, sans séparateur
		if ( null === $out['collective'] && ! self::has_separator( $names_str ) && self::looks_collective( $names_str ) ) {
			$out['collective'] = $names_str;
			return $out;
		}

		$parts = preg_split( '/\s*(?:,|;|\/|\+|&|\bet\b|\band\b)\s*/iu', $names_str, -1, PREG_SPLIT_NO_EMPTY );
		$clean = array();
		foreach ( $parts as $p ) {
			$p = trim( $p, " \t.-–—" );
			$p = trim( preg_replace( '/^(avec(\s+la\s+participation\s+de)?|by|feat\.?)\s+/iu', '', $p ) );
			if ( '' === $p || preg_match( '/^etc$/i', $p ) ) {
				continue;
			}
			$clean[] = $p;
		}

		// Nom de famille partagé : « Florentine et Alexandre Lamarche-Ovize »
		$last = end( $clean );
		$lw   = $last ? explode( ' ', $last ) : array();
		if ( count( $clean ) > 1 && count( $lw ) >= 2 && ! self::looks_collective( $last ) ) {
			$surname = implode( ' ', array_slice( $lw, 1 ) );
			foreach ( $clean as $i => $p ) {
				if ( $i < count( $clean ) - 1 && 1 === count( explode( ' ', $p ) ) && ! self::looks_collective( $p ) ) {
					$clean[ $i ]       = $p . ' ' . $surname;
					$out['warnings'][] = "« $p » complété en « {$clean[ $i ]} » (nom partagé).";
				}
			}
		}

		// Un collectif dont le nom contient « et », « & », « / » : « Collectif 1/6 », « Plein champs et compagnie »
		$has_single = false;
		foreach ( $clean as $p ) {
			if ( 1 === count( explode( ' ', $p ) ) ) {
				$has_single = true;
			}
		}
		if ( null === $out['collective'] && $has_single && 2 === count( $clean ) && self::looks_collective( $clean[0] ) ) {
			$out['collective'] = $names_str;
			$out['warnings']   = array();
			return $out;
		}

		foreach ( $clean as $p ) {
			if ( preg_match( '/[:|()]/u', $p ) || count( explode( ' ', $p ) ) > 5 ) {
				$out['review'][] = "Nom non reconnu : « $p ».";
				continue;
			}
			if ( count( self::name_tokens( $p ) ) < 2 && ! self::looks_collective( $p ) ) {
				$out['warnings'][] = "« $p » : un seul mot (prénom ou nom manquant ?).";
			}
			$out['names'][] = $p;
		}

		return $out;
	}

	/**
	 * Repère « structure SÉPARATEUR membres » avec « : », « | », « - » / « – ».
	 *
	 * @return array|null array( 'collective', 'members' ), array( 'review' => msg ) ou null si rien.
	 */
	private static function split_structure( $s ) {
		$seps = array(
			':' => '/\s*:\s*/u',
			'|' => '/\s*\|\s*/u',
			'-' => '/\s+[–—-]\s+/u',
		);
		foreach ( $seps as $label => $re ) {
			$parts = preg_split( $re, $s );
			if ( count( $parts ) < 2 ) {
				continue;
			}
			if ( count( $parts ) > 2 ) {
				return array( 'review' => "Structure complexe (plusieurs « $label »)" );
			}
			$left  = trim( $parts[0] );
			$right = trim( $parts[1] );
			$ll    = self::has_separator( $left );
			$rl    = self::has_separator( $right );

			if ( self::looks_collective( $left ) && ! self::looks_collective( $right ) ) {
				return array( 'collective' => $left, 'members' => $right );
			}
			if ( ! $ll && ( $rl || ':' === $label || '|' === $label ) ) {
				return array( 'collective' => $left, 'members' => $right );
			}
			if ( $ll && ! $rl ) {
				return array( 'collective' => $right, 'members' => $left ); // « A & B - Wagon Landscaping »
			}
			if ( ! $ll && ! $rl ) {
				return array( 'collective' => $left, 'members' => $right ); // « Serp - Pascale Dalix »
			}
			return array( 'review' => "Structure non reconnue autour de « $label »" );
		}
		return null;
	}

	public static function has_separator( $s ) {
		return (bool) preg_match( '/,|;|\/|\+|&|\bet\b|\band\b/iu', $s );
	}

	public static function looks_collective( $s ) {
		$t = self::name_tokens( $s );
		if ( ! $t ) {
			return false;
		}
		if ( in_array( $t[0], array( 'l', 'le', 'la' ), true ) && isset( $t[1] ) ) {
			array_shift( $t );
		}
		return in_array( $t[0], self::COLLECTIVE_WORDS, true ) || (bool) array_intersect( $t, self::STRUCTURE_WORDS );
	}

	/**
	 * Nom d'un nouveau terme : « Prénom Nom ».
	 * Un mot en MAJUSCULES est le nom de famille : « GOUYOU-BEAUCHAMPS Laurent » → « Laurent Gouyou-Beauchamps ».
	 * Une structure (studio, atelier…) garde son ordre, seule la casse est corrigée.
	 */
	public static function format_term_name( $name ) {
		$name  = trim( preg_replace( '/\s+/u', ' ', $name ) );
		$words = explode( ' ', $name );
		if ( self::looks_collective( $name ) ) {
			return array( 'name' => self::fix_case( $name ), 'warning' => null );
		}
		$upper = array();
		$other = array();
		foreach ( $words as $w ) {
			if ( self::is_upper_word( $w ) ) {
				$upper[] = self::title_case( $w );
			} else {
				$other[] = $w;
			}
		}
		if ( $upper && $other ) {
			return array( 'name' => implode( ' ', $other ) . ' ' . implode( ' ', $upper ), 'warning' => null );
		}
		return array( 'name' => implode( ' ', $upper ? $upper : $other ), 'warning' => null );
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

	private static function is_upper_word( $w ) {
		$letters = preg_replace( '/[^\p{L}]/u', '', $w );
		return mb_strlen( $letters, 'UTF-8' ) > 1 && mb_strtoupper( $letters, 'UTF-8' ) === $letters;
	}

	/** Tout en minuscules → Majuscule à chaque mot (« studio audal » → « Studio Audal »). Sinon inchangé. */
	public static function fix_case( $name ) {
		if ( preg_match( '/\p{L}/u', $name ) && mb_strtolower( $name, 'UTF-8' ) === $name ) {
			return self::title_case( $name );
		}
		return $name;
	}

	/**
	 * Remet un terme existant dans l'ordre « Prénom Nom », en gardant son orthographe.
	 * 1. D'après la fiche jardin (mêmes mots, ou mots proches en cas de faute de frappe).
	 * 2. Sinon d'après les prénoms connus (vus sur les fiches jardins).
	 * 3. Sinon : 'unknown', le terme reste tel quel.
	 *
	 * @return array( 'name' => string, 'method' => 'source'|'firstnames'|'none'|'unknown' )
	 */
	public static function reorder_term_name( $term_name, $source = '', $first_names = array() ) {
		$t_words = explode( ' ', trim( preg_replace( '/\s+/u', ' ', $term_name ) ) );
		if ( count( $t_words ) < 2 ) {
			return array( 'name' => $term_name, 'method' => 'none' );
		}
		$t_keys = array_map( array( __CLASS__, 'word_key' ), $t_words );

		if ( '' !== $source ) {
			$src     = self::format_term_name( self::clean_text( $source ) );
			$s_words = explode( ' ', $src['name'] );
			$s_keys  = array_map( array( __CLASS__, 'word_key' ), $s_words );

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
				if ( $best_cost <= 3 ) {
					$out = array();
					foreach ( $best as $idx ) {
						$out[] = $t_words[ $idx ];
					}
					return array( 'name' => implode( ' ', $out ), 'method' => 'source' );
				}
			}
			// Découpage différent (« Saint-Pierre » / « Saint Pierre ») : on se fie au prénom
			$sf = $s_keys[0];
			if ( $t_keys[0] === $sf ) {
				return array( 'name' => $term_name, 'method' => 'none' );
			}
			if ( end( $t_keys ) === $sf ) {
				$first = array_pop( $t_words );
				return array( 'name' => $first . ' ' . implode( ' ', $t_words ), 'method' => 'source' );
			}
		}

		if ( $first_names ) {
			$k0 = isset( $first_names[ $t_keys[0] ] );
			$kl = isset( $first_names[ end( $t_keys ) ] );
			if ( $k0 && ! $kl ) {
				return array( 'name' => $term_name, 'method' => 'none' );
			}
			if ( $kl && ! $k0 ) {
				$first = array_pop( $t_words );
				return array( 'name' => $first . ' ' . implode( ' ', $t_words ), 'method' => 'firstnames' );
			}
		}
		return array( 'name' => $term_name, 'method' => 'unknown' );
	}

	private static function word_key( $w ) {
		$w = mb_strtolower( remove_accents( $w ), 'UTF-8' );
		return preg_replace( '/[^a-z0-9]/', '', $w );
	}

	/** Prénoms vus sur toutes les fiches jardins (premier mot de chaque nom de personne). */
	private function collect_first_names() {
		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		foreach ( $ids as $id ) {
			$raw = (string) get_post_meta( $id, self::META_NAME, true );
			if ( '' === trim( $raw ) ) {
				continue;
			}
			$p = self::parse_names( $raw );
			foreach ( $p['names'] as $n ) {
				if ( self::looks_collective( $n ) ) {
					continue;
				}
				$w = explode( ' ', self::format_term_name( $n )['name'] );
				if ( count( $w ) >= 2 ) {
					$this->first_names[ self::word_key( $w[0] ) ] = true;
				}
			}
		}
	}

	/**
	 * Termes qu'aucun jardin migré n'a touchés : renommés en « Prénom Nom » seulement si l'ordre est sûr
	 * (prénom reconnu d'après les fiches jardins). Les structures et noms composés complexes sont laissés tels quels.
	 */
	private function rename_remaining_terms() {
		$out = array();
		foreach ( $this->terms as $id => $t ) {
			if ( $t['virtual'] || ! empty( $this->renamed[ $id ] ) || ! empty( $this->touched[ $id ] ) || ! empty( $this->created[ $id ] ) ) {
				continue;
			}
			$name = $t['name'];
			if ( self::looks_collective( $name ) ) {
				$fixed = self::fix_case( $name );
				if ( $fixed !== $name ) {
					$out[] = $this->do_rename( $id, $name, $fixed );
				}
				continue;
			}
			$words = explode( ' ', trim( $name ) );
			if ( count( $words ) < 2 || count( $words ) > 3 || preg_match( '/[&:()\/|.,0-9+]/u', $name ) ) {
				continue;
			}
			$r = self::reorder_term_name( $name, '', $this->first_names );
			if ( 'unknown' === $r['method'] ) {
				$out[] = array( 'id' => $id, 'from' => $name, 'to' => '' );
			} elseif ( $r['name'] !== $name ) {
				$out[] = $this->do_rename( $id, $name, $r['name'] );
			}
		}
		return $out;
	}

	private function do_rename( $id, $from, $to ) {
		if ( $this->write ) {
			$res = wp_update_term( $id, self::TAXONOMY, array( 'name' => $to ) );
			if ( is_wp_error( $res ) ) {
				return array( 'id' => $id, 'from' => $from, 'to' => '', 'error' => $res->get_error_message() );
			}
		}
		$this->terms[ $id ]['name'] = $to;
		$this->renamed[ $id ]       = true;
		$this->stats['terms_renamed']++;
		return array( 'id' => $id, 'from' => $from, 'to' => $to );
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

		$langs  = self::lang_blocks( $raw_bio );
		$per    = array(); // [lang][artist] => paragraphes
		$shared = array(); // [lang] => paragraphes
		$n      = count( $artist_names );

		// Repères par artiste : nom complet, nom de famille, prénom (unique dans le groupe)
		$marks  = array();
		$firsts = array();
		foreach ( $artist_names as $i => $name ) {
			$f     = self::format_term_name( self::clean_text( $name ) )['name'];
			$w     = explode( ' ', $f );
			$first = self::name_tokens( $w[0] );
			$marks[ $i ] = array(
				'full'  => self::name_tokens( $f ),
				'sur'   => ( count( $w ) > 1 && ! self::looks_collective( $f ) ) ? self::name_tokens( implode( ' ', array_slice( $w, 1 ) ) ) : array(),
				'first' => ( 1 === count( $first ) && strlen( $first[0] ) > 2 && count( $w ) > 1 ) ? $first[0] : '',
			);
			if ( '' !== $marks[ $i ]['first'] ) {
				$firsts[ $marks[ $i ]['first'] ] = isset( $firsts[ $marks[ $i ]['first'] ] ) ? $firsts[ $marks[ $i ]['first'] ] + 1 : 1;
			}
		}
		$surs = array();
		foreach ( $marks as $mk ) {
			$k          = implode( ' ', $mk['sur'] );
			$surs[ $k ] = isset( $surs[ $k ] ) ? $surs[ $k ] + 1 : 1;
		}

		foreach ( $langs as $lang => $text ) {
			$paragraphs = self::paragraphs( $text );

			if ( 1 === $n ) {
				$per[ $lang ][0] = $paragraphs;
				continue;
			}
			if ( count( $paragraphs ) < 2 ) {
				// Un seul paragraphe pour plusieurs artistes : texte commun
				$shared[ $lang ] = $paragraphs;
				continue;
			}

			$current = null;
			foreach ( $paragraphs as $p ) {
				$window = array_slice( self::name_tokens( $p ), 0, 15 ); // le sujet est en début de paragraphe
				// 1. nom complet ; 2. sinon nom de famille ou prénom, seulement s'ils sont propres à un artiste
				$found = array();
				foreach ( $marks as $i => $mk ) {
					if ( $mk['full'] && ! array_diff( $mk['full'], $window ) ) {
						$found[] = $i;
					}
				}
				if ( ! $found ) {
					foreach ( $marks as $i => $mk ) {
						$hit = ( $mk['sur'] && 1 === $surs[ implode( ' ', $mk['sur'] ) ] && ! array_diff( $mk['sur'], $window ) )
							|| ( '' !== $mk['first'] && 1 === $firsts[ $mk['first'] ] && in_array( $mk['first'], $window, true ) );
						if ( $hit ) {
							$found[] = $i;
						}
					}
				}
				$starts_shared = (bool) preg_match( self::SHARED_PARAGRAPH_START, mb_strtolower( wp_strip_all_tags( $p ), 'UTF-8' ) );

				if ( 1 === count( $found ) && ! $starts_shared ) {
					$current                    = $found[0];
					$per[ $lang ][ $current ][] = $p;
				} elseif ( ! $found && null !== $current && ! $starts_shared ) {
					$per[ $lang ][ $current ][] = $p;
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
		fputcsv( $fh, array( 'ID jardin', 'Jardin', 'Statut', 'Valeur d\'origine', 'Artiste (source)', 'Terme', 'ID terme', 'Correspondance', 'Renommé en', 'Bio', 'Override nom', 'Override bio', 'Notes' ), ';' );
		foreach ( $rows as $r ) {
			$artists = $r['artists'] ? $r['artists'] : array( array( 'source' => '', 'term_name' => '', 'term_id' => '', 'match_label' => '', 'rename_to' => '', 'bio_action' => '' ) );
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
						! empty( $a['rename_to'] ) ? $a['rename_to'] : '',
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
			fputcsv( $fh, array( '', '', '' === $r['to'] ? 'à vérifier' : 'renommé', '', '', $r['from'], $r['id'], '' === $r['to'] ? 'ordre prénom / nom inconnu' : '', $r['to'], '', '', '', 'Terme sans jardin à migrer' ), ';' );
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
