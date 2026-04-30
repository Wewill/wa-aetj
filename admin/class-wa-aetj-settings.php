<?php
/*
Define admin settings
*/
add_filter( 'mb_settings_pages', 'wa_aetj_settings');
function wa_aetj_settings( $settings_pages ) {
	$settings_pages[] = [
        'menu_title'      => __( 'Custom settings', 'wa_aetj' ),
        'id'              => 'custom-settings',
        'parent'          => 'options-general.php',
        'class'           => 'wa-aetj',
		'style'      => 'no-boxes',
        // 'tabs'            => [
        //     'edition'  => 'Edition',
        //     'archives' => 'Archives',
        //     'template' => 'Template',
        // ],
        // 'tab_style'       => 'left',
        // 'help_tabs'       => [
        //     [
        //         'title'   => 'Help me !',
        //         'content' => 'Lorem ipsum...',
        //     ],
        // ],
        'columns'         => 1,
        'customizer'      => false,
        'customizer_only' => false,
        'network'         => false,
        'icon_url'        => 'dashicons-filter',
    ];

	return $settings_pages;
}

add_filter( 'rwmb_meta_boxes', 'wa_aetj_settings_fields', 50);
function wa_aetj_settings_fields( $meta_boxes ) {
    $prefix = 'wa_aetj_';

    $meta_boxes[] = [
        'title'          => __( 'Boat settings', 'wa_aetj' ),
        'id'             => 'boat-settings',
        'settings_pages' => ['custom-settings'],
        // 'tab'            => 'edition',
        'fields'         => [
            [
                'name'              => __( 'Display boat front notice', 'wa_aetj' ),
                'id'                => $prefix . 'display_boat_notice',
                'type'              => 'switch',
                'label_description' => __( 'Check if you want to display boat front notice on preheader', 'wa_aetj' ),
                'std'               => true,
                'required'          => false,
                'clone'             => false,
                'clone_empty_start' => false,
                'hide_from_rest'    => false,
            ],
        ],
    ];

    return $meta_boxes;
}

function wa_aetj_get_display_boat_notice_from_setting_page() {
    $prefix = 'wa_aetj_';
    return rwmb_meta( $prefix . 'display_boat_notice', [ 'object_type' => 'setting' ], 'custom-settings' );
}

add_filter( 'rwmb_meta_boxes', 'wa_aetj_modal_settings_fields', 51 );
function wa_aetj_modal_settings_fields( $meta_boxes ) {
    $prefix = 'wa_aetj_';

    $meta_boxes[] = [
        'title'          => __( 'Modal settings', 'wa-aetj' ),
        'id'             => 'modal-settings',
        'settings_pages' => [ 'custom-settings' ],
        'fields'         => [
            [
                'name'              => __( 'Activer la modale', 'wa-aetj' ),
                'id'                => $prefix . 'modal_enabled',
                'type'              => 'switch',
                'label_description' => __( 'Affiche la modale sur les pages publiques', 'wa-aetj' ),
                'std'               => false,
            ],
            [
                'name'              => __( 'Image en-tête', 'wa-aetj' ),
                'id'                => $prefix . 'modal_header_image',
                'type'              => 'image_advanced',
                'max_file_uploads'  => 1,
                'label_description' => __( 'Image pleine largeur affichée tout en haut de la modale', 'wa-aetj' ),
            ],
            [
                'name'              => __( 'Logo', 'wa-aetj' ),
                'id'                => $prefix . 'modal_logo',
                'type'              => 'image_advanced',
                'max_file_uploads'  => 1,
                'label_description' => __( 'Logo affiché en haut de la modale', 'wa-aetj' ),
            ],
            [
                'type'  => 'divider',
                'after' => '<h3 style="margin:1rem 0 0.5rem">Version FR</h3>',
            ],
            [
                'name' => __( 'Texte (FR)', 'wa-aetj' ),
                'id'   => $prefix . 'modal_text_fr',
                'type' => 'textarea',
                'rows' => 4,
                'std'  => "Les Jardins de la Paix, lauréats 2026 d'un des Prix européens du patrimoine / Prix Europa Nostra\nSeul projet français distingué cette année, les Jardins de la Paix sont récompensés dans la catégorie Mobilisation et sensibilisation des citoyens.\nJusqu'au 12 mai, votez pour nous aider à remporter le Prix du public !",
            ],
            [
                'name' => __( 'Bouton 1 — Libellé (FR)', 'wa-aetj' ),
                'id'   => $prefix . 'modal_btn1_label_fr',
                'type' => 'text',
                'std'  => 'Voter',
            ],
            [
                'name' => __( 'Bouton 1 — URL (FR)', 'wa-aetj' ),
                'id'   => $prefix . 'modal_btn1_url_fr',
                'type' => 'url',
                'std'  => 'https://vote.europanostra.org/',
            ],
            [
                'name' => __( 'Bouton 2 — Libellé (FR)', 'wa-aetj' ),
                'id'   => $prefix . 'modal_btn2_label_fr',
                'type' => 'text',
                'std'  => "+ d'infos",
            ],
            [
                'name' => __( 'Bouton 2 — URL (FR)', 'wa-aetj' ),
                'id'   => $prefix . 'modal_btn2_url_fr',
                'type' => 'url',
                'std'  => 'https://www.artetjardins-hdf.com/directory-project/jardins-de-la-paix/',
            ],
            [
                'type'  => 'divider',
                'after' => '<h3 style="margin:1rem 0 0.5rem">Version UK</h3>',
            ],
            [
                'name' => __( 'Text (UK)', 'wa-aetj' ),
                'id'   => $prefix . 'modal_text_uk',
                'type' => 'textarea',
                'rows' => 4,
                'std'  => "Jardins de la Paix, 2026 Winners of a European Heritage Award / Europa Nostra Award\nThe only French project recognised this year, Jardins de la Paix has been awarded in the category Citizens' Engagement and Awareness-raising.\nUntil 12 May, cast your vote to help us win the Public Choice Award!",
            ],
            [
                'name' => __( 'Button 1 — Label (UK)', 'wa-aetj' ),
                'id'   => $prefix . 'modal_btn1_label_uk',
                'type' => 'text',
                'std'  => 'Vote',
            ],
            [
                'name' => __( 'Button 1 — URL (UK)', 'wa-aetj' ),
                'id'   => $prefix . 'modal_btn1_url_uk',
                'type' => 'url',
                'std'  => 'https://vote.europanostra.org/',
            ],
            [
                'name' => __( 'Button 2 — Label (UK)', 'wa-aetj' ),
                'id'   => $prefix . 'modal_btn2_label_uk',
                'type' => 'text',
                'std'  => 'More info',
            ],
            [
                'name' => __( 'Button 2 — URL (UK)', 'wa-aetj' ),
                'id'   => $prefix . 'modal_btn2_url_uk',
                'type' => 'url',
                'std'  => 'https://www.artetjardins-hdf.com/directory-project/jardins-de-la-paix/',
            ],
        ],
    ];

    return $meta_boxes;
}