<?php
/**
 * 6-Language Living EU EAA / BFSG / RGAA Accessibility Statement Engine.
 *
 * Supports EN, DE, FR, ES, NL, IT.
 * Free tier: basic English draft. Solo+: all 6 languages + live open known barriers.
 *
 * Enforces WP.org Guideline 9: NEVER auto-claims full conformance without
 * explicit manual keyboard & screen-reader sign-off metadata.
 *
 * @package BarrierLens
 */

defined( 'ABSPATH' ) || exit;

class BarrierLens_Statement {

	const OPTION_KEY = 'barrierlens_statement';

	/**
	 * Supported statement language codes.
	 *
	 * @var array
	 */
	const LANGUAGES = array(
		'en' => 'English (EN)',
		'de' => 'Deutsch — BFSG (DE)',
		'fr' => 'Français — RGAA (FR)',
		'es' => 'Español (ES)',
		'nl' => 'Nederlands (NL)',
		'it' => 'Italiano (IT)',
	);

	/**
	 * Default statement option fields.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'language'                 => 'en',
			'organization_name'        => get_bloginfo( 'name' ),
			'site_url'                 => home_url( '/' ),
			'contact_email'            => get_option( 'admin_email', '' ),
			'contact_phone'            => '',
			'contact_address'          => '',
			'conformance_level'        => 'not_evaluated',
			'manual_signoff_confirmed' => false,
			'manual_signoff_date'      => '',
			'manual_signoff_reviewer'  => '',
			'custom_known_limitations' => '',
			'disproportionate_burden'  => '',
			'preparation_method'       => 'self_and_automated',
			'include_live_barriers'    => true,
			'auto_detect_language'     => false,
			'statement_page_id'        => 0,
			// Country-specific enforcement & mediation fields.
			'de_market_surveillance'   => 'MLBF (Marktüberwachungsstelle der Länder für die Barrierefreiheit von Produkten und Dienstleistungen), c/o Ministerium für Arbeit, Soziales, Gesundheit und Gleichstellung Sachsen-Anhalt, Turmschanzenstraße 25, 39114 Magdeburg',
			'de_conciliation_body'     => 'Schlichtungsstelle nach dem Behindertengleichstellungsgesetz (BGG), Mauerstraße 53, 10117 Berlin (https://www.schlichtungsstelle-bgg.de)',
			'fr_defenseur_des_droits'  => 'Défenseur des droits — Libre réponse 71120, 75342 Paris CEDEX 07 (https://formulaire.defenseurdesdroits.fr)',
			'fr_multiyear_plan_url'    => '',
			'es_enforcement_body'      => 'Dirección General de Estrategia Digital / autoridad competente conforme al Real Decreto 193/2023 y la Ley 11/2023',
			'nl_enforcement_body'      => 'Autoriteit Consument & Markt (ACM) / Inspectie — Europese Toegankelijkheidswet (EAA)',
			'it_enforcement_body'      => 'AgID — Agenzia per l\'Italia Digitale / Difensore civico per il digitale (https://www.agid.gov.it)',
		);
	}

	/**
	 * Load saved statement settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$stored = get_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			return self::defaults();
		}
		return array_merge( self::defaults(), $stored );
	}

	/**
	 * Resolve effective conformance status enforcing Guideline 9 manual sign-off rule.
	 *
	 * @param array $settings Statement settings.
	 * @return string One of not_evaluated|partially_conformant|non_conformant|conformant_manual_verified.
	 */
	public static function resolve_conformance_level( $settings ) {
		$requested = isset( $settings['conformance_level'] ) ? (string) $settings['conformance_level'] : 'not_evaluated';
		$allowed   = array( 'not_evaluated', 'partially_conformant', 'non_conformant', 'conformant_manual_verified' );
		if ( ! in_array( $requested, $allowed, true ) ) {
			$requested = 'not_evaluated';
		}

		if ( 'conformant_manual_verified' === $requested ) {
			$confirmed = ! empty( $settings['manual_signoff_confirmed'] );
			$date      = trim( isset( $settings['manual_signoff_date'] ) ? (string) $settings['manual_signoff_date'] : '' );
			$reviewer  = trim( isset( $settings['manual_signoff_reviewer'] ) ? (string) $settings['manual_signoff_reviewer'] : '' );
			if ( ! $confirmed || '' === $date || '' === $reviewer ) {
				return 'not_evaluated';
			}
		}

		return $requested;
	}

	/**
	 * Detect active site language for EU Accessibility Statements.
	 * Checks in order: Polylang -> WPML -> TranslatePress -> WP locale.
	 *
	 * @return string Two-letter language code supported by LANGUAGES, or 'en'.
	 */
	public static function detect_active_language() {
		$candidate = '';

		// 1. Polylang.
		if ( function_exists( 'pll_current_language' ) ) {
			$pll = pll_current_language( 'slug' );
			if ( is_string( $pll ) && '' !== trim( $pll ) ) {
				$candidate = $pll;
			}
		}

		// 2. WPML.
		if ( '' === $candidate ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Official WPML read-only hook for multilingual interoperability.
			$wpml = apply_filters( 'wpml_current_language', null );
			if ( is_string( $wpml ) && '' !== trim( $wpml ) ) {
				$candidate = $wpml;
			} elseif ( defined( 'ICL_LANGUAGE_CODE' ) && is_string( ICL_LANGUAGE_CODE ) && '' !== trim( ICL_LANGUAGE_CODE ) ) {
				$candidate = ICL_LANGUAGE_CODE;
			}
		}

		// 3. TranslatePress.
		if ( '' === $candidate && isset( $GLOBALS['TRP_LANGUAGE'] ) && is_string( $GLOBALS['TRP_LANGUAGE'] ) && '' !== trim( $GLOBALS['TRP_LANGUAGE'] ) ) {
			$candidate = $GLOBALS['TRP_LANGUAGE'];
		}

		// 4. WordPress locale.
		if ( '' === $candidate ) {
			if ( function_exists( 'determine_locale' ) ) {
				$candidate = (string) determine_locale();
			} elseif ( function_exists( 'get_locale' ) ) {
				$candidate = (string) get_locale();
			}
		}

		$normalized = strtolower( substr( trim( $candidate ), 0, 2 ) );
		if ( isset( self::LANGUAGES[ $normalized ] ) ) {
			return $normalized;
		}
		return 'en';
	}

	/**
	 * Render escaped HTML accessibility statement.
	 *
	 * @param string $lang_override Optional language override (auto|en|de|fr|es|nl|it).
	 * @param array  $options       Optional runtime overrides (settings, scan_date, open_issues).
	 * @return string Safe HTML markup.
	 */
	public static function render( $lang_override = '', $options = array() ) {
		$settings    = isset( $options['settings'] ) && is_array( $options['settings'] )
			? array_merge( self::defaults(), $options['settings'] )
			: self::get_settings();
		$is_paid     = BarrierLens_License::can_use( 'multilang_statements' );
		$override    = strtolower( trim( (string) $lang_override ) );
		$saved_lang  = strtolower( trim( (string) $settings['language'] ) );

		// Precedence: explicit lang (other than 'auto') > auto-detect (when 'auto' or toggle ON) > saved default > 'en'.
		if ( '' !== $override && 'auto' !== $override ) {
			$requested = $override;
		} elseif ( 'auto' === $override || ! empty( $settings['auto_detect_language'] ) ) {
			$requested = self::detect_active_language();
		} else {
			$requested = $saved_lang;
		}

		if ( ! isset( self::LANGUAGES[ $requested ] ) ) {
			$requested = 'en';
		}
		// Enforce server-side tier gate: Free tier generates English draft only.
		$lang = $is_paid ? $requested : 'en';

		$conformance = self::resolve_conformance_level( $settings );
		$copy        = self::get_locale_strings( $lang );

		$org_name    = '' !== trim( (string) $settings['organization_name'] ) ? (string) $settings['organization_name'] : get_bloginfo( 'name' );
		$site_url    = '' !== trim( (string) $settings['site_url'] ) ? (string) $settings['site_url'] : home_url( '/' );
		$scan_date   = isset( $options['scan_date'] ) ? (string) $options['scan_date'] : BarrierLens_DB::get_latest_scan_date();
		$open_issues = array();

		if ( $is_paid && ! empty( $settings['include_live_barriers'] ) ) {
			$open_issues = isset( $options['open_issues'] ) && is_array( $options['open_issues'] )
				? $options['open_issues']
				: BarrierLens_DB::get_open_issues_for_statement( 15 );
		}

		$downgraded_warning = ( 'conformant_manual_verified' === ( isset( $settings['conformance_level'] ) ? $settings['conformance_level'] : '' ) && 'conformant_manual_verified' !== $conformance );

		$out  = '<section class="barrierlens-statement" lang="' . esc_attr( $lang ) . '" aria-label="' . esc_attr( $copy['title'] ) . '">';
		$out .= '<h2>' . esc_html( $copy['title'] ) . '</h2>';
		$out .= '<p>' . sprintf( esc_html( $copy['intro'] ), esc_html( $org_name ), '<a href="' . esc_url( $site_url ) . '">' . esc_html( $site_url ) . '</a>' ) . '</p>';

		$out .= '<h3>' . esc_html( $copy['status_heading'] ) . '</h3>';
		$out .= '<p><strong>' . esc_html( $copy['status_labels'][ $conformance ] ) . '</strong> — ' . esc_html( $copy['status_body'][ $conformance ] ) . '</p>';

		if ( $downgraded_warning ) {
			$out .= '<p class="barrierlens-statement-note">' . esc_html( $copy['manual_required_note'] ) . '</p>';
		}

		$out .= '<p class="barrierlens-statement-caveat">' . esc_html( $copy['automated_caveat'] ) . '</p>';

		// Assessment date & manual sign-off metadata.
		$out .= '<h3>' . esc_html( $copy['prep_heading'] ) . '</h3>';
		$out .= '<ul>';
		$out .= '<li><strong>' . esc_html( $copy['last_scan_label'] ) . ':</strong> ' . esc_html( '' !== $scan_date ? $scan_date : $copy['no_scan_yet'] ) . '</li>';
		$out .= '<li><strong>' . esc_html( $copy['method_label'] ) . ':</strong> ' . esc_html( $copy['method_value'] ) . '</li>';
		if ( 'conformant_manual_verified' === $conformance ) {
			$out .= '<li><strong>' . esc_html( $copy['reviewer_label'] ) . ':</strong> ' . esc_html( (string) $settings['manual_signoff_reviewer'] ) . ' (' . esc_html( (string) $settings['manual_signoff_date'] ) . ')</li>';
		}
		if ( 'fr' === $lang && '' !== trim( (string) $settings['fr_multiyear_plan_url'] ) ) {
			$plan_url = esc_url( (string) $settings['fr_multiyear_plan_url'] );
			$out     .= '<li><strong>' . esc_html( $copy['plan_label'] ) . ':</strong> <a href="' . $plan_url . '">' . esc_html( $plan_url ) . '</a></li>';
		}
		$out .= '</ul>';

		// Known limitations (manual + live open barriers on Solo+).
		$out .= '<h3>' . esc_html( $copy['limitations_heading'] ) . '</h3>';
		if ( '' !== trim( (string) $settings['custom_known_limitations'] ) ) {
			$out .= '<p>' . nl2br( esc_html( (string) $settings['custom_known_limitations'] ) ) . '</p>';
		}
		if ( '' !== trim( (string) $settings['disproportionate_burden'] ) ) {
			$out .= '<p><strong>' . esc_html( $copy['burden_label'] ) . ':</strong> ' . esc_html( (string) $settings['disproportionate_burden'] ) . '</p>';
		}

		if ( $is_paid && ! empty( $settings['include_live_barriers'] ) ) {
			if ( ! empty( $open_issues ) ) {
				$out .= '<h4>' . esc_html( $copy['live_barriers_heading'] ) . '</h4>';
				$out .= '<ul>';
				foreach ( $open_issues as $item ) {
					$rule    = isset( $item['rule_id'] ) ? (string) $item['rule_id'] : '';
					$sc      = isset( $item['wcag_sc'] ) ? (string) $item['wcag_sc'] : '';
					$msg     = isset( $item['message'] ) ? (string) $item['message'] : '';
					$count   = isset( $item['count'] ) ? (int) $item['count'] : 1;
					$label   = '' !== $sc ? $sc : $rule;
					$out    .= '<li><strong>' . esc_html( $label ) . '</strong> (' . esc_html( (string) $count ) . '): ' . esc_html( $msg ) . '</li>';
				}
				$out .= '</ul>';
			} else {
				$out .= '<p>' . esc_html( $copy['no_open_automated'] ) . '</p>';
			}
		} elseif ( '' === trim( (string) $settings['custom_known_limitations'] ) ) {
			$out .= '<p>' . esc_html( $copy['manual_list_hint'] ) . '</p>';
		}

		// Feedback & contact details.
		$out .= '<h3>' . esc_html( $copy['contact_heading'] ) . '</h3>';
		$out .= '<p>' . esc_html( $copy['contact_intro'] ) . '</p>';
		$out .= '<ul>';
		if ( '' !== trim( (string) $settings['contact_email'] ) ) {
			$email = sanitize_email( (string) $settings['contact_email'] );
			if ( '' !== $email ) {
				$out .= '<li><strong>E-Mail:</strong> <a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a></li>';
			}
		}
		if ( '' !== trim( (string) $settings['contact_phone'] ) ) {
			$out .= '<li><strong>' . esc_html( $copy['phone_label'] ) . ':</strong> ' . esc_html( (string) $settings['contact_phone'] ) . '</li>';
		}
		if ( '' !== trim( (string) $settings['contact_address'] ) ) {
			$out .= '<li><strong>' . esc_html( $copy['address_label'] ) . ':</strong> ' . esc_html( (string) $settings['contact_address'] ) . '</li>';
		}
		$out .= '</ul>';

		// Country-specific enforcement / conciliation section.
		$out .= '<h3>' . esc_html( $copy['enforcement_heading'] ) . '</h3>';
		if ( 'de' === $lang ) {
			$out .= '<p><strong>Marktüberwachungsstelle (BFSG / MLBF):</strong> ' . esc_html( (string) $settings['de_market_surveillance'] ) . '</p>';
			$out .= '<p><strong>Schlichtungsstelle nach dem Behindertengleichstellungsgesetz (BGG):</strong> ' . esc_html( (string) $settings['de_conciliation_body'] ) . '</p>';
		} elseif ( 'fr' === $lang ) {
			$out .= '<p>' . esc_html( $copy['enforcement_body'] ) . '</p>';
			$out .= '<p><strong>Défenseur des droits :</strong> ' . esc_html( (string) $settings['fr_defenseur_des_droits'] ) . '</p>';
		} elseif ( 'es' === $lang ) {
			$out .= '<p>' . esc_html( (string) $settings['es_enforcement_body'] ) . '</p>';
		} elseif ( 'nl' === $lang ) {
			$out .= '<p>' . esc_html( (string) $settings['nl_enforcement_body'] ) . '</p>';
		} elseif ( 'it' === $lang ) {
			$out .= '<p>' . esc_html( (string) $settings['it_enforcement_body'] ) . '</p>';
		} else {
			$out .= '<p>' . esc_html( $copy['enforcement_body'] ) . '</p>';
		}

		$out .= '</section>';
		return $out;
	}

	/**
	 * Create or publish a WordPress page containing the statement shortcode.
	 *
	 * @param string $post_status 'draft' or 'publish'.
	 * @return array{ok: bool, post_id?: int, edit_url?: string, permalink?: string, error?: string}
	 */
	public static function create_statement_page( $post_status = 'draft' ) {
		$status   = 'publish' === $post_status ? 'publish' : 'draft';
		$settings = self::get_settings();
		$lang     = BarrierLens_License::can_use( 'multilang_statements' ) ? (string) $settings['language'] : 'en';
		$copy     = self::get_locale_strings( $lang );

		$content  = '[barrierlens_statement lang="' . sanitize_key( $lang ) . '"]';
		if ( BarrierLens_License::can_use( 'feedback_form' ) ) {
			$content .= "\n\n" . '[barrierlens_feedback]';
		}

		$post_id = wp_insert_post(
			array(
				'post_title'   => $copy['title'],
				'post_content' => $content,
				'post_status'  => $status,
				'post_type'    => 'page',
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return array(
				'ok'    => false,
				'error' => $post_id->get_error_message(),
			);
		}

		$settings['statement_page_id'] = (int) $post_id;
		update_option( self::OPTION_KEY, $settings, false );

		return array(
			'ok'        => true,
			'post_id'   => (int) $post_id,
			'edit_url'  => (string) get_edit_post_link( (int) $post_id, 'raw' ),
			'permalink' => (string) get_permalink( (int) $post_id ),
		);
	}

	/**
	 * Return native, legally structured copy for each supported EU language.
	 *
	 * Notice: Deliberately avoids overclaiming full or guaranteed legal conformity.
	 *
	 * @param string $lang Language code.
	 * @return array
	 */
	public static function get_locale_strings( $lang ) {
		$locales = array(
			'en' => array(
				'title'                 => 'Accessibility Statement',
				'intro'                 => '%1$s is committed to improving digital accessibility for %2$s in alignment with WCAG 2.2 Level AA, EN 301 549, and the European Accessibility Act (Directive (EU) 2019/882).',
				'status_heading'        => 'Conformance Status',
				'status_labels'         => array(
					'not_evaluated'              => 'Assessment in progress (not yet fully verified)',
					'partially_conformant'       => 'Partially conformant',
					'non_conformant'             => 'Non-conformant (remediation underway)',
					'conformant_manual_verified' => 'Substantially conformant (manual review signed off)',
				),
				'status_body'           => array(
					'not_evaluated'              => 'This website is undergoing automated and manual accessibility evaluation against WCAG 2.2 AA.',
					'partially_conformant'       => 'Some parts of the content do not yet fully meet WCAG 2.2 Level AA due to known barriers listed below.',
					'non_conformant'             => 'Several accessibility barriers remain open and are prioritized for remediation.',
					'conformant_manual_verified' => 'Based on documented manual keyboard, screen-reader, and automated checks signed off by the reviewer named below, no unresolved Level A/AA barriers were identified at the time of review. Accessibility requires ongoing testing as content changes.',
				),
				'manual_required_note'  => 'Full conformance wording is withheld because manual keyboard and screen-reader sign-off metadata (confirmation, date, reviewer) is incomplete.',
				'automated_caveat'      => 'Testing disclosure: Automated browser and PHP checks typically detect around 30–50% of WCAG issues. Manual keyboard navigation, focus management, zoom/reflow, and screen-reader testing remain necessary.',
				'prep_heading'          => 'Preparation and Review',
				'last_scan_label'       => 'Latest automated scan date (UTC)',
				'no_scan_yet'           => 'Not scanned yet',
				'method_label'          => 'Assessment method',
				'method_value'          => 'Local automated WCAG 2.2 checks combined with manual verification checklists',
				'reviewer_label'        => 'Manual sign-off reviewer',
				'plan_label'            => 'Multi-year plan',
				'limitations_heading'   => 'Known Accessibility Limitations',
				'burden_label'          => 'Disproportionate burden notes',
				'live_barriers_heading' => 'Currently tracked automated findings',
				'no_open_automated'     => 'No unresolved automated issues are currently listed from the latest scan. Manual checks are still required.',
				'manual_list_hint'      => 'Document any remaining keyboard, media caption, or PDF/UA barriers here after manual review.',
				'contact_heading'       => 'Feedback and Contact Information',
				'contact_intro'         => 'If you encounter an accessibility barrier on this website or need content in an alternative format, please contact us:',
				'phone_label'           => 'Phone',
				'address_label'         => 'Address',
				'enforcement_heading'   => 'Enforcement Procedure',
				'enforcement_body'      => 'If you do not receive a satisfactory response within a reasonable period, you may contact the competent national market surveillance authority or equality body in your EU Member State.',
			),
			'de' => array(
				'title'                 => 'Erklärung zur Barrierefreiheit',
				'intro'                 => '%1$s ist bemüht, die Website %2$s im Einklang mit dem Barrierefreiheitsstärkungsgesetz (BFSG), der BFSGV, der EN 301 549 sowie der WCAG 2.2 Stufe AA barrierefrei zugänglich zu machen.',
				'status_heading'        => 'Stand der Vereinbarkeit mit den Anforderungen',
				'status_labels'         => array(
					'not_evaluated'              => 'Bewertung läuft (noch nicht vollständig manuell geprüft)',
					'partially_conformant'       => 'Teilweise vereinbar',
					'non_conformant'             => 'Nicht vereinbar (Behebung geplant)',
					'conformant_manual_verified' => 'Nach manueller Prüfung weitgehend vereinbar',
				),
				'status_body'           => array(
					'not_evaluated'              => 'Diese Website wird derzeit automatisiert und manuell anhand der WCAG 2.2 AA und des BFSG bewertet.',
					'partially_conformant'       => 'Aufgrund der nachstehend aufgeführten bekannten Barrieren ist diese Website derzeit nur teilweise mit den Anforderungen des BFSG vereinbar.',
					'non_conformant'             => 'Es bestehen derzeit wesentliche Barrieren, die schrittweise behoben werden.',
					'conformant_manual_verified' => 'Auf Grundlage einer dokumentierten manuellen Tastatur- und Screenreader-Prüfung sowie automatisierter Tests wurden zum Prüfzeitpunkt keine offenen A/AA-Barrieren festgestellt. Barrierefreiheit erfordert laufende Prüfungen bei Inhaltsänderungen.',
				),
				'manual_required_note'  => 'Eine positive Vereinbarkeitsangabe wird nicht automatisch ausgegeben, solange die manuelle Freigabe (Bestätigung, Datum, Prüfperson) fehlt.',
				'automated_caveat'      => 'Prüfhinweis: Automatisierte Prüfwerkzeuge erkennen in der Regel nur etwa 30–50 % aller WCAG-Kriterien. Manuelle Tastatur-, Kontrast-, Zoom- und Screenreader-Tests sind zwingend erforderlich.',
				'prep_heading'          => 'Erstellung dieser Erklärung',
				'last_scan_label'       => 'Datum des letzten automatisierten Scans (UTC)',
				'no_scan_yet'           => 'Noch kein Scan durchgeführt',
				'method_label'          => 'Bewertungsmethode',
				'method_value'          => 'Lokale automatisierte WCAG-2.2-Prüfung sowie manuelle Prüfcheckliste (Tastatur und Screenreader)',
				'reviewer_label'        => 'Manuelle Prüfung freigegeben durch',
				'plan_label'            => 'Maßnahmenplan',
				'limitations_heading'   => 'Nicht barrierefreie Inhalte und bekannte Barrieren',
				'burden_label'          => 'Hinweise zur unverhältnismäßigen Belastung',
				'live_barriers_heading' => 'Aktuell erfasste automatisierte Befunde',
				'no_open_automated'     => 'Aus dem letzten automatisierten Scan liegen keine offenen Befunde vor. Eine manuelle Prüfung bleibt dennoch erforderlich.',
				'manual_list_hint'      => 'Bitte dokumentieren Sie hier nach manueller Prüfung verbleibende Barrieren (z. B. Untertitel, Tastaturbedienung, PDF/UA).',
				'contact_heading'       => 'Feedback und Kontaktangaben',
				'contact_intro'         => 'Sind Ihnen Mängel beim barrierefreien Zugang zu Inhalten aufgefallen? Nutzen Sie bitte die folgenden Kontaktmöglichkeiten:',
				'phone_label'           => 'Telefon',
				'address_label'         => 'Anschrift',
				'enforcement_heading'   => 'Marktüberwachungsstelle und Schlichtungsverfahren',
				'enforcement_body'      => '',
			),
			'fr' => array(
				'title'                 => 'Déclaration d\'accessibilité',
				'intro'                 => '%1$s s\'engage à rendre le site %2$s accessible conformément au RGAA 4.1.2, à la norme EN 301 549, aux WCAG 2.2 niveau AA et à la directive européenne sur l\'accessibilité (EAA).',
				'status_heading'        => 'État de conformité',
				'status_labels'         => array(
					'not_evaluated'              => 'En cours d\'évaluation (vérification manuelle requise)',
					'partially_conformant'       => 'Partiellement conforme',
					'non_conformant'             => 'Non conforme',
					'conformant_manual_verified' => 'Substantiellement conforme (audit manuel validé)',
				),
				'status_body'           => array(
					'not_evaluated'              => 'Ce site fait actuellement l\'objet d\'une évaluation combinant contrôles automatisés locaux et revue manuelle RGAA / WCAG 2.2 AA.',
					'partially_conformant'       => 'Le site est partiellement conforme au RGAA en raison des non-conformités énumérées ci-dessous.',
					'non_conformant'             => 'Plusieurs non-conformités majeures restent à corriger dans le cadre du plan d\'action.',
					'conformant_manual_verified' => 'Sur la base d\'un contrôle manuel clavier et lecteur d\'écran documenté et signé ci-dessous, aucune barrière bloquante A/AA n\'a été relevée à la date de revue. Un suivi continu reste nécessaire.',
				),
				'manual_required_note'  => 'La mention de conformité validée manuellement est désactivée tant que la confirmation, la date et le nom du réviseur ne sont pas renseignés.',
				'automated_caveat'      => 'Avertissement : les tests automatisés détectent environ 30 à 50 % des critères d\'accessibilité. Une vérification manuelle (clavier, lecteurs d\'écran, zoom, documents PDF) reste indispensable.',
				'prep_heading'          => 'Établissement de cette déclaration',
				'last_scan_label'       => 'Dernière analyse automatisée (UTC)',
				'no_scan_yet'           => 'Aucune analyse enregistrée',
				'method_label'          => 'Méthode d\'évaluation',
				'method_value'          => 'Auto-évaluation locale automatisée WCAG 2.2 complétée par des grilles de contrôle manuelles',
				'reviewer_label'        => 'Revue manuelle validée par',
				'plan_label'            => 'Schéma pluriannuel / Plan d\'action',
				'limitations_heading'   => 'Contenus non accessibles',
				'burden_label'          => 'Dérogations pour charge disproportionnée',
				'live_barriers_heading' => 'Anomalies automatisées actuellement suivies',
				'no_open_automated'     => 'Aucune anomalie automatisée ouverte n\'est signalée lors de la dernière analyse. Les contrôles manuels restent nécessaires.',
				'manual_list_hint'      => 'Renseignez ici les non-conformités restantes après revue manuelle RGAA (PDF, sous-titres, parcours clavier).',
				'contact_heading'       => 'Retour d\'information et contact',
				'contact_intro'         => 'Si vous n\'arrivez pas à accéder à un contenu ou un service, vous pouvez contacter notre équipe pour être orienté vers une alternative accessible :',
				'phone_label'           => 'Téléphone',
				'address_label'         => 'Adresse',
				'enforcement_heading'   => 'Voies de recours',
				'enforcement_body'      => 'Cette procédure est à utiliser si vous avez signalé au responsable du site un défaut d\'accessibilité et n\'avez pas obtenu de réponse satisfaisante.',
			),
			'es' => array(
				'title'                 => 'Declaración de accesibilidad',
				'intro'                 => '%1$s se compromete a mejorar la accesibilidad digital de %2$s conforme a las WCAG 2.2 nivel AA, la norma EN 301 549 y el Acta Europea de Accesibilidad (Directiva (UE) 2019/882).',
				'status_heading'        => 'Situación de cumplimiento',
				'status_labels'         => array(
					'not_evaluated'              => 'Evaluación en curso (verificación manual pendiente)',
					'partially_conformant'       => 'Parcialmente conforme',
					'non_conformant'             => 'No conforme',
					'conformant_manual_verified' => 'Sustancialmente conforme (revisión manual firmada)',
				),
				'status_body'           => array(
					'not_evaluated'              => 'Este sitio web se encuentra en proceso de evaluación automatizada y manual.',
					'partially_conformant'       => 'Este sitio web es parcialmente conforme debido a las barreras conocidas que se detallan a continuación.',
					'non_conformant'             => 'Existen barreras de accesibilidad abiertas en proceso de corrección.',
					'conformant_manual_verified' => 'Según las pruebas manuales de teclado y lector de pantalla firmadas por la persona revisora indicada, no se detectaron barreras A/AA abiertas en la fecha de revisión.',
				),
				'manual_required_note'  => 'No se declara conformidad total sin confirmación manual, fecha y persona revisora.',
				'automated_caveat'      => 'Nota: las comprobaciones automatizadas detectan aproximadamente el 30–50 % de los problemas WCAG. Se requiere verificación manual con teclado y lector de pantalla.',
				'prep_heading'          => 'Preparación de la declaración',
				'last_scan_label'       => 'Último análisis automatizado (UTC)',
				'no_scan_yet'           => 'Sin análisis todavía',
				'method_label'          => 'Método de evaluación',
				'method_value'          => 'Análisis local automatizado WCAG 2.2 combinado con revisión manual',
				'reviewer_label'        => 'Revisión manual firmada por',
				'plan_label'            => 'Plan de mejora',
				'limitations_heading'   => 'Contenido no accesible',
				'burden_label'          => 'Carga desproporcionada',
				'live_barriers_heading' => 'Incidencias automatizadas en seguimiento',
				'no_open_automated'     => 'No hay incidencias automatizadas abiertas en el último análisis. La revisión manual sigue siendo necesaria.',
				'manual_list_hint'      => 'Documente aquí cualquier barrera adicional detectada en pruebas manuales.',
				'contact_heading'       => 'Observaciones y datos de contacto',
				'contact_intro'         => 'Puede comunicar barreras de accesibilidad o solicitar formatos alternativos en:',
				'phone_label'           => 'Teléfono',
				'address_label'         => 'Dirección',
				'enforcement_heading'   => 'Procedimiento de aplicación',
				'enforcement_body'      => '',
			),
			'nl' => array(
				'title'                 => 'Toegankelijkheidsverklaring',
				'intro'                 => '%1$s streeft ernaar de website %2$s toegankelijk te maken conform WCAG 2.2 niveau AA, EN 301 549 en de Europese Toegankelijkheidswet (EAA).',
				'status_heading'        => 'Nalevingsstatus',
				'status_labels'         => array(
					'not_evaluated'              => 'Beoordeling loopt (handmatige controle vereist)',
					'partially_conformant'       => 'Gedeeltelijk conform',
					'non_conformant'             => 'Niet conform',
					'conformant_manual_verified' => 'Grotendeels conform (handmatig beoordeeld)',
				),
				'status_body'           => array(
					'not_evaluated'              => 'Deze website wordt momenteel lokaal geautomatiseerd en handmatig beoordeeld.',
					'partially_conformant'       => 'Deze website voldoet gedeeltelijk vanwege de onderstaande bekende toegankelijkheidsbeperkingen.',
					'non_conformant'             => 'Er staan nog toegankelijkheidsproblemen open die worden opgelost.',
					'conformant_manual_verified' => 'Op basis van gedocumenteerde handmatige toetsenbord- en schermlezercontroles zijn ten tijde van de beoordeling geen open A/AA-barrières vastgesteld.',
				),
				'manual_required_note'  => 'Volledige conformiteit wordt niet weergegeven zonder handmatige bevestiging, datum en beoordelaar.',
				'automated_caveat'      => 'Let op: geautomatiseerde controles vinden doorgaans circa 30–50% van de WCAG-problemen. Handmatige toetsenbord- en schermlezertesten blijven noodzakelijk.',
				'prep_heading'          => 'Opstelling van deze verklaring',
				'last_scan_label'       => 'Laatste geautomatiseerde scan (UTC)',
				'no_scan_yet'           => 'Nog niet gescand',
				'method_label'          => 'Beoordelingsmethode',
				'method_value'          => 'Lokale geautomatiseerde WCAG 2.2-checks gecombineerd met handmatige checklist',
				'reviewer_label'        => 'Handmatig afgetekend door',
				'plan_label'            => 'Verbeterplan',
				'limitations_heading'   => 'Bekende toegankelijkheidsbeperkingen',
				'burden_label'          => 'Onevenredige belasting',
				'live_barriers_heading' => 'Actuele geautomatiseerde bevindingen',
				'no_open_automated'     => 'Geen open geautomatiseerde bevindingen in de laatste scan. Handmatige controle blijft vereist.',
				'manual_list_hint'      => 'Vermeld hier aanvullende knelpunten uit handmatige testen (zoals PDF/UA of ondertiteling).',
				'contact_heading'       => 'Feedback en contact',
				'contact_intro'         => 'Ervaart u een toegankelijkheidsprobleem of heeft u een alternatief formaat nodig? Neem contact op via:',
				'phone_label'           => 'Telefoon',
				'address_label'         => 'Adres',
				'enforcement_heading'   => 'Handhavingsprocedure',
				'enforcement_body'      => '',
			),
			'it' => array(
				'title'                 => 'Dichiarazione di accessibilità',
				'intro'                 => '%1$s si impegna a rendere il sito %2$s accessibile in conformità alle WCAG 2.2 livello AA, alla norma EN 301 549 e all\'European Accessibility Act (Direttiva (UE) 2019/882).',
				'status_heading'        => 'Stato di conformità',
				'status_labels'         => array(
					'not_evaluated'              => 'Valutazione in corso (verifica manuale richiesta)',
					'partially_conformant'       => 'Parzialmente conforme',
					'non_conformant'             => 'Non conforme',
					'conformant_manual_verified' => 'Sostanzialmente conforme (verifica manuale approvata)',
				),
				'status_body'           => array(
					'not_evaluated'              => 'Questo sito è attualmente oggetto di valutazione automatizzata e manuale.',
					'partially_conformant'       => 'Questo sito è parzialmente conforme a causa delle barriere note elencate di seguito.',
					'non_conformant'             => 'Sono presenti barriere di accessibilità ancora in corso di risoluzione.',
					'conformant_manual_verified' => 'In base alla verifica manuale da tastiera e screen reader firmata dal revisore indicato, non sono state riscontrate barriere A/AA aperte alla data del controllo.',
				),
				'manual_required_note'  => 'La dichiarazione di conformità validata non viene mostrata senza conferma manuale, data e nome del revisore.',
				'automated_caveat'      => 'Nota: i controlli automatici rilevano indicativamente il 30–50% dei problemi WCAG. Restano indispensabili test manuali da tastiera e con screen reader.',
				'prep_heading'          => 'Redazione della dichiarazione',
				'last_scan_label'       => 'Ultima scansione automatizzata (UTC)',
				'no_scan_yet'           => 'Nessuna scansione eseguita',
				'method_label'          => 'Metodo di valutazione',
				'method_value'          => 'Controlli locali automatizzati WCAG 2.2 integrati da verifica manuale',
				'reviewer_label'        => 'Revisore firma manuale',
				'plan_label'            => 'Piano di miglioramento',
				'limitations_heading'   => 'Contenuti non accessibili',
				'burden_label'          => 'Onere sproporzionato',
				'live_barriers_heading' => 'Segnalazioni automatiche attualmente tracciate',
				'no_open_automated'     => 'Nessuna segnalazione automatica aperta dall\'ultima scansione. La verifica manuale rimane necessaria.',
				'manual_list_hint'      => 'Documentare qui eventuali limitazioni emerse dai test manuali (es. PDF/UA, sottotitoli).',
				'contact_heading'       => 'Feedback e contatti',
				'contact_intro'         => 'Per segnalare barriere di accessibilità o richiedere un formato alternativo:',
				'phone_label'           => 'Telefono',
				'address_label'         => 'Indirizzo',
				'enforcement_heading'   => 'Procedura di attuazione',
				'enforcement_body'      => '',
			),
		);

		return isset( $locales[ $lang ] ) ? $locales[ $lang ] : $locales['en'];
	}
}
