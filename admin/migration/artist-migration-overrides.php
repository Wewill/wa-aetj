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
		// 'Collectif CLAP' => 'Collectif CLAP / Creative Landscape Process',
	),

	/*
	 * Réglages par jardin (clé = ID du jardin).
	 *   'skip'       => true                      : ne pas traiter ce jardin
	 *   'artists'    => array( 'Prénom Nom', … )  : artistes à rattacher (recherchés puis créés si absents)
	 *   'collective' => 'Nom du collectif'        : valeur de sf_directory_artist_name_override
	 *   'term_ids'   => array( 12, 34 )           : rattacher ces termes existants
	 *
	 * Cas particuliers, écrits tels quels (pas de découpage ni de renommage) :
	 *   'terms'         => array( array( 'name' => '…', 'description' => '…' ), … )
	 *   'name_override' => '…' ou true (= valeur d'origine du champ nom)
	 *   'bio_override'  => '…' ou true (= bio d'origine)
	 */
	'posts'   => array(

		// Crue – « Pauline Cap, Manu Vanderveken & Openfield : Giulia Devis Arthur Stache et Nicolas Warrant »
		6842 => array(
			'terms'         => array(
				array( 'name' => 'Pauline Cap' ),
				array( 'name' => 'Manu Vanderveken' ),
				array( 'name' => 'Openfield : Giulia Devis Arthur Stache et Nicolas Warrant' ),
			),
			'name_override' => true, // « Pauline Cap, Manu Vanderveken & Openfield : Giulia Devis Arthur Stache et Nicolas Warrant »
			'bio_override'  => true, // bio d'origine (« Composée de cinq membres… »)
		),

		// Autour du saule – étudiants DN MADe du lycée Édouard Branly
		6482 => array(
			'terms'         => array(
				array( 'name' => 'DN MADE' ),
			),
			'name_override' => true, // = valeur d'origine du champ nom
			'bio_override'  => true, // = bio d'origine
		),

		// Loge des vagabondes – Studio ACTE & LMNL
		6449 => array(
			'terms' => array(
				array(
					'name'        => 'Studio Acte, Estelle Barriol & Fanny Bordes',
					'description' => "Fondé en 2020 par l'architecte Estelle Barriol à Rotterdam, et rejoint en 2023 par l'architecte Fanny Bordes Studio ACTE repense les modes de construction en plaçant le chantier et les matériaux au cœur du processus de conception. S’inspirant des procédés vernaculaires, le studio se concentre sur une approche low-tech, géo et bio-sourcée, soutenue par la recherche appliquée et l’expérimentation à l’échelle 1:1.

À travers une démarche transdisciplinaire, le travail du studio inclut des architectures à petite et grande échelle, de la recherche sur les matériaux et l'auto-construction, visant à trouver des solutions concrètes face à l’épuisement des ressources et la fragilité des écosystèmes. Par une méthode Design and Build, Studio ACTE repense l’acte de bâtir en impliquant une approche pratique et l'exploration du réemploi.",
				),
				array(
					'name'        => 'LMNL : Erica Chladová & Robert van der Pol',
					'description' => "LMNL office [for architecture and landscape] est un studio néerlandais spécialisé dans la conception de paysages naturalistes et l’architecture en matériaux naturels. Fondé en 2017 par Erica Chladová (architecte et paysagiste) et Robert van der Pol (paysagiste).

En plus de l'architecture sur mesure, nous concevons des paysages naturalistes, grands et petits, qui prennent en compte le changement climatique et y répondent selon les besoins. Le paysage n'est pas subordonné à la structure – en revanche, la structure est secondaire par rapport à son environnement. Notre objectif est de concevoir l'interaction entre l'architecture et son paysage afin de créer des espaces plus ludiques, puissants et vivables, tournés vers l'avenir. En parallèle de notre pratique de conception, nous développons un laboratoire de jardin, de design et de paysage appelé grondvorm, où nous travaillons à transformer un champ agricole abandonné de deux hectares en un paysage biodiverse et culturellement pertinent, avec des prairies de fleurs sauvages, des haies indigènes, une petite forêt, des bordures pérennes, des ruches et un grand potager.",
				),
			),
		),

		// Border Land – EVM Landskab & Thiirmann Have & Landskab
		4743 => array(
			'terms'         => array(
				array( 'name' => 'Landskab' ),
			),
			'name_override' => true,
			'bio_override'  => true,
		),

		// Le jardin brise-lames – Piano Paysage & Atelier L. Paysage
		// NB : « Pierre David » placé avec Piano Paysage (cf. la description), pas avec Atelier L. Paysage.
		1460 => array(
			'terms'        => array(
				array(
					'name'        => 'Piano Paysage : Gwenaëlle Charrier et Pierre David',
					'description' => 'Fondé en 2016 par deux paysagistes, Gwenaëlle Charrier et Pierre David, Piano Paysage place au cœur de sa démarche la transformation des territoires autour de la Méditerranée.',
				),
				array(
					'name'        => 'Atelier L. Paysage : Florine Lacroix et David Belamy',
					'description' => "Fondé en 2016, Atelier L. Paysage se compose aussi de deux paysagistes, Florine Lacroix et David Belamy, dont les aménagements mettent l'accent sur les plantes et leurs ressources. Tous ont étudié sur les bancs de l'École Nationale Supérieure de Paysage de Versailles - Marseille, où ils ont appris écologie, l'économie de projet, le génie du lieu et le dessin de l'espace.",
				),
			),
			'bio_override' => "Fondé en 2016 par deux paysagistes, Gwenaëlle Charrier et Pierre David, Piano Paysage place au cœur de sa démarche la transformation des territoires autour de la Méditerranée.

Fondé également en 2016, Atelier L. Paysage se compose aussi de deux paysagistes, Florine Lacroix et David Belamy, dont les aménagements mettent l'accent sur les plantes et leurs ressources. Tous ont étudié sur les bancs de l'École Nationale Supérieure de Paysage de Versailles - Marseille, où ils ont appris écologie, l'économie de projet, le génie du lieu et le dessin de l'espace.",
		),

		// Le jardin du pot commun – Le jardinier des villes & Öklo
		448 => array(
			'terms'        => array(
				array( 'name' => 'Le jardinier des villes : Cléo Borzykowski et Antoine Gabillon' ),
				array( 'name' => 'Öklo : Anna Katharina Calmet' ),
			),
			'bio_override' => true,
		),
	),
);
