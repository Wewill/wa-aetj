<?php
/**
 * Corrections manuelles pour la migration des artistes.
 * À remplir après l'essai, pour les jardins marqués « À vérifier ».
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(

	/*
	 * Alias globaux : nom tel qu'écrit sur la fiche jardin => nom exact du terme à utiliser.
	 * Sert pour les fautes trop fortes, les homonymes ou un nom écrit autrement.
	 * Si le terme n'existe pas, il est créé avec ce nom.
	 */
	'aliases' => array(
		// 'Alix Eoche Duvall' => 'Eoche-Duval Alix',
	),

	/*
	 * Réglages par jardin (clé = ID du jardin).
	 *   'skip'       => true                      : ne pas traiter ce jardin
	 *   'artists'    => array( 'Nom Prénom', … )  : noms des termes à utiliser tels quels
	 *   'collective' => 'Nom du collectif'        : valeur de sf_directory_artist_name_override
	 *   'term_ids'   => array( 12, 34 )           : rattacher ces termes existants
	 */
	'posts'   => array(
		// 1234 => array( 'skip' => true ),
		// 5678 => array( 'collective' => 'Collectif Etc', 'artists' => array( 'Dupont Marie', 'Martin Paul' ) ),
	),
);
