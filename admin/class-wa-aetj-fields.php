<?php
/**
 * Register the post types custom meta fields.
 *
 * @since    1.4
 */

function register_custom_meta_fields() {
	add_filter( 'rwmb_meta_boxes', 'directory_artist_override_fields', 10 );
}

/**
 * Jardins (CPT directory) › Artistes : affichage
 * Les artistes sont rattachés via la taxonomie directory-artist.
 * Ces champs ne servent qu'à remplacer l'affichage (collectif, duo, bio commune).
 */
function directory_artist_override_fields( $meta_boxes ) {
	$prefix = 'sf_';

	$meta_boxes[] = array(
		'title'      => __( 'Artistes › Affichage', 'wa-aetj' ),
		'id'         => 'directory-artist-override',
		'post_types' => array( 'directory' ),
		'context'    => 'normal',
		'priority'   => 'high',
		'fields'     => array(
			array(
				'name'              => __( 'Nom affiché', 'wa-aetj' ),
				'id'                => $prefix . 'directory_artist_name_override',
				'type'              => 'text',
				'label_description' => __( '<span class="label">INFO</span> Nom de l\'artiste, du collectif ou du groupe FORCÉ. Vide = noms des artistes rattachés.', 'wa-aetj' ),
			),
			array(
				'name'              => __( 'Bio commune', 'wa-aetj' ),
				'id'                => $prefix . 'directory_artist_bio_override',
				'type'              => 'textarea',
				'rows'              => 6,
				'label_description' => __( '<span class="label">INFO</span> Bio(s) de l\'artiste, du collectif ou du groupe FORCÉ. Les bios individuelles sont dans les fiches artistes.', 'wa-aetj' ),
			),
		),
	);

	return $meta_boxes;
}
