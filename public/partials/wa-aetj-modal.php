<?php
/**
 * Modal template.
 *
 * Available: $settings (array)
 *
 * @package    Wa_AetJ
 * @subpackage Wa_AetJ/public/partials
 */
?>
<div id="wa-aetj-modal-overlay" class="wa-aetj-modal-overlay" role="dialog" aria-modal="true">
	<div class="wa-aetj-modal-container">

		<button
			class="wa-aetj-modal-close"
			type="button"
			aria-label="<?php esc_attr_e( 'Fermer la modale', 'wa-aetj' ); ?>"
		>
			<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
				<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
			</svg>
		</button>

		<?php if ( ! empty( $settings['header_image_url'] ) ) : ?>
		<div class="wa-aetj-modal-header">
			<img src="<?php echo esc_url( $settings['header_image_url'] ); ?>" alt="">
		</div>
		<?php endif; ?>

		<div class="wa-aetj-modal-body">

		<div class="wa-aetj-modal-lang-switcher">
			<button class="wa-aetj-lang-btn active" data-lang="fr" aria-pressed="true">FR</button>
			<button class="wa-aetj-lang-btn" data-lang="uk" aria-pressed="false">UK</button>
		</div>

		<?php if ( ! empty( $settings['logo_url'] ) ) : ?>
		<div class="wa-aetj-modal-logo">
			<img src="<?php echo esc_url( $settings['logo_url'] ); ?>" alt="">
		</div>
		<?php endif; ?>

		<div class="wa-aetj-modal-content wa-aetj-lang-fr" lang="fr">
			<?php echo wp_kses_post( $settings['text_fr'] ); ?>
		</div>
		<div class="wa-aetj-modal-content wa-aetj-lang-uk" lang="en" hidden>
			<?php echo wp_kses_post( $settings['text_uk'] ); ?>
		</div>

		<div class="wa-aetj-modal-buttons wa-aetj-lang-fr">
			<?php if ( ! empty( $settings['btn1_label_fr'] ) ) : ?>
			<a href="<?php echo esc_url( $settings['btn1_url_fr'] ); ?>" class="wa-aetj-btn wa-aetj-btn-primary">
				<?php echo esc_html( $settings['btn1_label_fr'] ); ?>
			</a>
			<?php endif; ?>
			<?php if ( ! empty( $settings['btn2_label_fr'] ) ) : ?>
			<a href="<?php echo esc_url( $settings['btn2_url_fr'] ); ?>" class="wa-aetj-btn wa-aetj-btn-secondary">
				<?php echo esc_html( $settings['btn2_label_fr'] ); ?>
			</a>
			<?php endif; ?>
		</div>
		<div class="wa-aetj-modal-buttons wa-aetj-lang-uk" hidden>
			<?php if ( ! empty( $settings['btn1_label_uk'] ) ) : ?>
			<a href="<?php echo esc_url( $settings['btn1_url_uk'] ); ?>" class="wa-aetj-btn wa-aetj-btn-primary">
				<?php echo esc_html( $settings['btn1_label_uk'] ); ?>
			</a>
			<?php endif; ?>
			<?php if ( ! empty( $settings['btn2_label_uk'] ) ) : ?>
			<a href="<?php echo esc_url( $settings['btn2_url_uk'] ); ?>" class="wa-aetj-btn wa-aetj-btn-secondary">
				<?php echo esc_html( $settings['btn2_label_uk'] ); ?>
			</a>
			<?php endif; ?>
		</div>

		<div class="wa-aetj-modal-footer">
			<label class="wa-aetj-switch-label">
				<span class="wa-aetj-toggle">
					<input type="checkbox" id="wa-aetj-dont-show" class="wa-aetj-toggle-input">
					<span class="wa-aetj-toggle-slider"></span>
				</span>
				<span class="wa-aetj-dont-show-text"
					data-fr="<?php esc_attr_e( 'Ne plus afficher cette modale', 'wa-aetj' ); ?>"
					data-uk="<?php esc_attr_e( "Don't show this modal again", 'wa-aetj' ); ?>">
					<?php esc_html_e( 'Ne plus afficher cette modale', 'wa-aetj' ); ?>
				</span>
			</label>
		</div>

		</div><!-- .wa-aetj-modal-body -->

	</div>
</div>
