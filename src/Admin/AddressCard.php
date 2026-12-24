<?php
/**
 * The card that asks about, or explains, a site address that looks like a copy's.
 *
 * @package AryanX\Axle\StagingGuard
 */

namespace AryanX\Axle\StagingGuard\Admin;

use AryanX\Axle\StagingGuard\Environment;

defined( 'ABSPATH' ) || exit;

/**
 * Shows one card at the top of Tools > Staging Guard, never anywhere else.
 *
 * It asks while the address looks like a copy's and nothing else says what the
 * site is, and it explains while the address is why the guards are on. Each
 * user can dismiss it until the address changes.
 */
final class AddressCard {

	public const USER_META = 'axle_staging_guard_address_dismissed';

	/**
	 * Environment detection.
	 *
	 * @var Environment
	 */
	private Environment $environment;

	/**
	 * Sets up the card.
	 *
	 * @param Environment $environment Environment detection.
	 */
	public function __construct( Environment $environment ) {
		$this->environment = $environment;
	}

	/**
	 * Hides the card for the current user while the address stays the same.
	 */
	public function dismiss(): void {
		update_user_meta( get_current_user_id(), self::USER_META, Environment::hash( $this->environment->address() ) );
	}

	/**
	 * Which card applies: ask, guarded or an empty string.
	 *
	 * @return string
	 */
	public function kind(): string {
		if ( 'address' === $this->environment->source() ) {
			return 'guarded';
		}

		return 'default' === $this->environment->source() && null !== $this->environment->address_match() ? 'ask' : '';
	}

	/**
	 * Whether the current user sees the card.
	 *
	 * @return bool
	 */
	public function is_shown(): bool {
		return '' !== $this->kind()
			&& (string) get_user_meta( get_current_user_id(), self::USER_META, true ) !== Environment::hash( $this->environment->address() );
	}

	/**
	 * Prints the card.
	 *
	 * @param callable $button Prints a one-button form: task, label, classes.
	 * @param callable $hidden Prints the fields every form of the screen needs, for a task.
	 */
	public function render( callable $button, callable $hidden ): void {
		if ( ! $this->is_shown() ) {
			return;
		}

		$asking = 'ask' === $this->kind();
		?>
		<section class="axle-card axle-card--dismissible axle-sg-address" id="axle-sg-address" aria-labelledby="axle-sg-address-title">
			<h2 class="axle-card__title" id="axle-sg-address-title"><?php echo esc_html( $asking ? $this->question() : $this->reason() ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php $hidden( 'dismiss_address' ); ?>
				<?php AxleUi::dismiss_button(); ?>
			</form>
			<p>
				<?php
				echo esc_html(
					$asking
						? __( 'Nothing changes until you answer. On a copy, the guards stop email to real people. On the live site, the production lock makes every later copy count as staging.', 'axle-staging-guard' )
						: __( 'Email from this site is handled as email from a copy. If customers use this address, say so and the guards turn off.', 'axle-staging-guard' )
				);
				?>
			</p>
			<div class="axle-actions">
				<?php
				if ( $asking ) {
					$button( 'confirm_copy', __( 'It is a copy, guard it', 'axle-staging-guard' ), 'button button-primary' );
				}
				$button( 'address_live', __( 'It is the live site', 'axle-staging-guard' ), 'button' );
				?>
			</div>
		</section>
		<?php
	}

	/**
	 * The question asked about an address.
	 *
	 * @return string
	 */
	private function question(): string {
		/* translators: %s: site address. */
		$question = sprintf( __( 'This address looks like a copy: %s. Is this the live site?', 'axle-staging-guard' ), $this->environment->address() );

		/**
		 * Filters the question asked about an address that looks like a copy's.
		 *
		 * @param string $question Default names the address and asks whether it is the live site.
		 * @param string $address  Site address without its scheme.
		 */
		$filtered = (string) apply_filters( 'axle_staging_guard_address_question', $question, $this->environment->address() );

		return '' !== trim( $filtered ) ? $filtered : $question;
	}

	/**
	 * Why the guards are on.
	 *
	 * @return string
	 */
	private function reason(): string {
		if ( $this->environment->is_confirmed_copy() ) {
			return __( 'Guards are on because this address was confirmed as a copy. Is this the live site after all?', 'axle-staging-guard' );
		}

		return 'local' === $this->environment->type()
			? __( 'Guards are on because this address only works on a computer or a private network. Is this the live site after all?', 'axle-staging-guard' )
			: __( 'Guards are on because this address belongs to a host\'s staging domain. Is this the live site after all?', 'axle-staging-guard' );
	}
}
