<?php
/**
 * Frontend display & shortcode handler for Technocid Events Manager.
 *
 * Implements the [technocid_events] shortcode, event card HTML rendering,
 * and responsive grid CSS styling matching Malvern Panalytical's layout.
 *
 * @package Technocid_Events_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Class TEM_Frontend
 */
class TEM_Frontend {

    /**
     * Register shortcode hook.
     */
    public static function init() {
        add_shortcode( 'technocid_events', array( __CLASS__, 'shortcode' ) );
    }

    /**
     * Inline CSS rules for the frontend events grid and responsive cards.
     * Matches Malvern Panalytical's official overview cards.
     *
     * @return string
     */
    public static function frontend_css() {
        return '<style id="tem-styles">
.tem-container {
    width: 100%;
    margin: 0 auto 36px !important;
    padding: 0 16px;
    box-sizing: border-box;
    display: block;
    clear: both;
    position: relative;
}
.tem-container.tem-container--standard {
    max-width: 1040px;
    margin-left: auto !important;
    margin-right: auto !important;
}
.tem-container.tem-container--wide,
.tem-container.alignwide {
    max-width: 1360px;
    margin-left: auto !important;
    margin-right: auto !important;
}
@media (min-width: 1024px) {
    .tem-container.tem-container--wide {
        width: min(calc(100vw - 48px), 1360px);
        max-width: 1360px;
        margin-left: calc(50% - min(calc(100vw - 48px), 1360px) / 2) !important;
        margin-right: calc(50% - min(calc(100vw - 48px), 1360px) / 2) !important;
    }
}
.tem-container.alignfull {
    max-width: 100%;
    margin-left: auto !important;
    margin-right: auto !important;
}
.tem-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(260px, 310px));
    justify-content: center;
    gap: 24px;
    margin: 0 auto 28px;
    padding: 0;
    align-items: stretch;
    width: 100%;
    box-sizing: border-box;
}
.tem-grid *, .tem-grid *::before, .tem-grid *::after {
    box-sizing: border-box;
}
.tem-grid .tem-card {
    display: flex;
    flex-direction: column;
    background: #004b56;
    border-radius: 6px;
    overflow: hidden;
    box-shadow: 0 4px 16px rgba(0, 47, 60, 0.12);
    transition: transform 0.25s ease, box-shadow 0.25s ease;
    margin: 0 auto;
    border: none;
    width: 100%;
    max-width: 320px;
    box-sizing: border-box;
    text-align: left;
}
.tem-grid .tem-card:hover {
    box-shadow: 0 10px 28px rgba(0, 47, 60, 0.22);
    transform: translateY(-4px);
}
.tem-grid .tem-card-header {
    position: relative;
    width: 100%;
    height: 175px;
    background: #004b56;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: center;
}
.tem-grid .tem-badge-pill {
    position: absolute;
    top: 10px;
    right: 10px;
    z-index: 3;
    background: rgba(220, 245, 250, 0.94);
    color: #004b56;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.02em;
    padding: 3px 9px;
    border-radius: 4px;
    box-shadow: 0 2px 6px rgba(0, 0, 0, 0.12);
    line-height: 1.3;
}
.tem-grid .tem-image-link {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 100%;
    height: 100%;
    background: #004b56;
    text-decoration: none;
    border: 0;
    overflow: hidden;
}
.tem-grid .tem-image-link img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: cover;
    object-position: center;
    margin: 0;
    border: 0;
    box-shadow: none;
    transition: transform 0.3s ease;
}
.tem-grid .tem-card:hover .tem-image-link img {
    transform: scale(1.03);
}
.tem-grid .tem-card-body {
    flex: 1 1 auto;
    display: flex;
    flex-direction: column;
    padding: 18px 18px 18px;
    background: #004b56;
    color: #ffffff;
}
.tem-grid .tem-meta-when {
    margin-bottom: 12px;
}
.tem-grid .tem-date-large {
    font-size: 25px;
    font-weight: 800;
    line-height: 1.1;
    color: #ffffff;
    letter-spacing: -0.02em;
    margin-bottom: 5px;
}
.tem-grid .tem-time-sub {
    font-size: 12.5px;
    color: #b2d7e0;
    line-height: 1.4;
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px;
}
.tem-grid .tem-lang-tag {
    color: #d8edf2;
    font-weight: 600;
}
.tem-grid .tem-recorded-date {
    font-size: 12.5px;
    font-weight: 600;
    color: #b2d7e0;
    line-height: 1.4;
}
.tem-grid .tem-sep {
    opacity: 0.6;
    margin: 0 3px;
}
.tem-grid .tem-title {
    margin: 0 0 14px;
    padding: 0;
    font-size: 16px;
    line-height: 1.35;
    font-weight: 700;
    color: #ffffff;
}
.tem-grid .tem-title a {
    color: #ffffff !important;
    text-decoration: none !important;
    transition: color 0.2s ease;
}
.tem-grid .tem-title a:hover {
    color: #52e396 !important;
}
.tem-grid .tem-specs {
    margin: 0 0 16px;
    font-size: 12.5px;
    flex: 1 0 auto;
}
.tem-grid .tem-spec-group {
    margin-bottom: 10px;
}
.tem-grid .tem-spec-group:last-child {
    margin-bottom: 0;
}
.tem-grid .tem-spec-label {
    display: block;
    font-size: 11.5px;
    font-weight: 700;
    color: #82b3be;
    margin-bottom: 2px;
    text-transform: capitalize;
}
.tem-grid .tem-spec-list {
    margin: 0;
    padding: 0;
    list-style: none;
}
.tem-grid .tem-spec-list li {
    font-size: 12.5px;
    color: #ffffff;
    line-height: 1.4;
    margin-bottom: 1px;
}
.tem-grid .tem-card-footer {
    margin-top: auto;
    padding-top: 12px;
}
.tem-grid .tem-btn {
    display: block;
    width: 100%;
    padding: 10px 14px;
    text-align: center;
    font-size: 13.5px;
    font-weight: 700;
    line-height: 1.3;
    border-radius: 4px;
    text-decoration: none !important;
    cursor: pointer;
    transition: all 0.2s ease;
}
.tem-grid .tem-btn--book {
    background: #00a850;
    color: #ffffff !important;
    border: none;
}
.tem-grid .tem-btn--book:hover, .tem-grid .tem-btn--book:focus {
    background: #008f43;
    transform: translateY(-1px);
    box-shadow: 0 4px 10px rgba(0, 168, 80, 0.3);
}
.tem-grid .tem-btn--watch {
    background: transparent;
    color: #ffffff !important;
    border: 1.5px solid #82b3be;
}
.tem-grid .tem-btn--watch:hover, .tem-grid .tem-btn--watch:focus {
    background: rgba(255, 255, 255, 0.15);
    border-color: #ffffff;
    transform: translateY(-1px);
}
/* If date is placed on top */
.tem-grid .tem-card--date-top .tem-meta-when {
    padding: 14px 18px 12px;
    background: #004b56;
    border-bottom: 1px solid rgba(255, 255, 255, 0.12);
    margin-bottom: 0;
}
.tem-empty {
    padding: 24px;
    color: #004b56;
    font-weight: 600;
    background: #f4faf6;
    border-radius: 6px;
    text-align: center;
}
@media (max-width: 600px) {
    .tem-grid {
        grid-template-columns: minmax(0, 320px) !important;
        gap: 16px;
    }
}
</style>';
    }

    /**
     * Shortcode handler [technocid_events limit="all" columns="3" type="" lang="" date_position="default"].
     *
     * @param array $atts Shortcode attributes.
     * @return string Rendered HTML.
     */
    public static function shortcode( $atts ) {
        TEM_Helpers::maybe_visitor_sync();
        TEM_Helpers::maybe_trash_expired_events();

        $saved_pos       = get_option( 'tem_date_position', 'default' );
        $saved_cols      = (int) get_option( 'tem_default_columns', 4 );
        $saved_container = (string) get_option( 'tem_container_width', 'wide' );

        $atts = shortcode_atts(
            array(
                'limit'         => 'all',
                'columns'       => $saved_cols,
                'container'     => $saved_container,
                'type'          => '',
                'lang'          => '',
                'date_position' => $saved_pos,
            ),
            $atts,
            'technocid_events'
        );

        // Normalize limit: accepts numbers, or "all" to show all events.
        $raw_limit = is_string( $atts['limit'] ) ? strtolower( trim( $atts['limit'] ) ) : (string) $atts['limit'];
        if ( 'all' === $raw_limit || '0' === $raw_limit || '-1' === $raw_limit || '' === $raw_limit ) {
            $limit = 0; // 0 means show all events without limit
        } else {
            $limit = max( 0, intval( $raw_limit ) );
        }

        $columns       = min( 4, max( 1, absint( $atts['columns'] ) ) );
        $container     = in_array( $atts['container'], array( 'wide', 'standard' ), true ) ? $atts['container'] : 'wide';
        $type          = sanitize_key( $atts['type'] );
        $lang          = in_array( $atts['lang'], array( 'en', 'fr', 'all' ), true ) ? sanitize_key( $atts['lang'] ) : '';
        $date_position = in_array( $atts['date_position'], array( 'default', 'top' ), true ) ? sanitize_key( $atts['date_position'] ) : 'default';
        $now           = time();

        // Build meta query filters.
        $meta_query = array(
            'relation' => 'AND',
            // Filter 1: Must not be hidden.
            array(
                'relation' => 'OR',
                array(
                    'key'     => '_is_hidden',
                    'compare' => 'NOT EXISTS',
                ),
                array(
                    'key'     => '_is_hidden',
                    'value'   => 'yes',
                    'compare' => '!=',
                ),
            ),
        );

        // Optional filter by event type.
        if ( '' !== $type ) {
            $meta_query[] = array(
                'key'     => '_event_type',
                'value'   => $type,
                'compare' => '=',
            );
        }

        // Filter by language: If 'both' or 'all', display all banners together.
        // Otherwise, strictly filter by the active button language ('fr' or 'en').
        $target_lang = ! empty( $lang ) ? $lang : TEM_Helpers::get_current_language();
        if ( 'all' !== $target_lang && 'both' !== $target_lang ) {
            $meta_query[] = array(
                'key'     => '_event_language',
                'value'   => $target_lang,
                'compare' => '=',
            );
        }

        // Query published event post IDs.
        $raw_ids = get_posts(
            array(
                'post_type'        => Technocid_Events_Manager::POST_TYPE,
                'post_status'      => 'publish',
                'posts_per_page'   => -1,
                'fields'           => 'ids',
                'orderby'          => 'ID',
                'no_found_rows'    => true,
                'suppress_filters' => true,
                'meta_query'       => $meta_query,
            )
        );

        // Filter expired events:
        // - Manual events: Follow manual expiration time unless _tem_keep_expired_visible is set to 'yes'.
        // - API events (Option 1): The supplier website is the single source of truth.
        //   As long as the offer is present at the supplier, it remains visible.
        //   During active visitor browsing, background sync runs every 10 minutes to verify against
        //   the supplier. If the supplier deletes the offer, it is moved to Trash.
        $ids = array();
        foreach ( $raw_ids as $id ) {
            $source = (string) get_post_meta( $id, '_sync_source', true );
            if ( empty( $source ) ) {
                $source = 'manual';
            }

            if ( 'manual' === $source ) {
                $event_type  = (string) get_post_meta( $id, '_event_type', true );
                $is_recorded = ( 'recorded-webinar' === $event_type );

                // Recorded webinars never expire and stay accessible on-demand:
                if ( ! $is_recorded ) {
                    $end_ts = (int) get_post_meta( $id, '_event_end_timestamp', true );
                    if ( $end_ts <= 0 ) {
                        $end_ts = TEM_Helpers::get_event_expiry_timestamp( $id );
                    }
                    $is_expired = ( $end_ts > 0 && $end_ts <= $now );

                    if ( $is_expired ) {
                        $keep = (string) get_post_meta( $id, '_tem_keep_expired_visible', true );
                        if ( 'yes' !== $keep ) {
                            continue;
                        }
                    }
                }
            }

            $ids[] = (int) $id;
        }

        // Ensure CSS is output once per request.
        static $css_printed = false;
        $output             = '';
        if ( ! $css_printed ) {
            $output     .= self::frontend_css();
            $css_printed = true;
        }

        if ( empty( $ids ) ) {
            $empty_text = ( 'fr' === ( ! empty( $lang ) ? $lang : TEM_Helpers::get_current_language() ) )
                ? 'Aucun événement à venir pour le moment.'
                : esc_html__( 'No upcoming events at the moment.', 'technocid-events-manager' );
            return $output . '<p class="tem-empty">' . esc_html( $empty_text ) . '</p>';
        }

        // Prepare sorting: Live & upcoming events first (soonest first), followed by recorded webinars (most recent first).
        $items = array();
        foreach ( $ids as $id ) {
            $start   = TEM_Helpers::parse_dt( (string) get_post_meta( $id, '_event_start_datetime', true ) );
            $items[] = array(
                'id'       => (int) $id,
                'ts'       => $start ? $start->getTimestamp() : 0,
                'recorded' => ( 'recorded-webinar' === get_post_meta( $id, '_event_type', true ) ),
            );
        }

        usort(
            $items,
            static function ( $a, $b ) {
                if ( $a['recorded'] !== $b['recorded'] ) {
                    return $a['recorded'] ? 1 : -1;
                }
                return $a['recorded'] ? ( $b['ts'] <=> $a['ts'] ) : ( $a['ts'] <=> $b['ts'] );
            }
        );

        // Apply count limit if limit > 0.
        if ( $limit > 0 ) {
            $items = array_slice( $items, 0, $limit );
        }

        $is_wide         = ( 'wide' === $container );
        $container_class = 'tem-container ' . ( $is_wide ? 'alignwide tem-container--wide' : 'tem-container--standard' );
        $col_max         = min( 4, max( 1, (int) $columns ) );
        $max_grid_width  = ( $col_max * 310 ) + ( ( $col_max - 1 ) * 24 );
        $grid_style      = ' style="max-width:' . (int) $max_grid_width . 'px;"';

        $output         .= '<div class="' . esc_attr( $container_class ) . '">';
        $output         .= '<div class="tem-grid"' . $grid_style . '>';
        foreach ( $items as $item ) {
            $output .= self::render_card( $item['id'], $date_position );
        }
        $output .= '</div>';
        $output .= '</div>';

        return $output;
    }

    /**
     * Render single event card HTML matching Malvern Panalytical's official layout.
     *
     * @param int    $post_id       Event post ID.
     * @param string $date_position 'default' (below image) or 'top' (above image).
     * @return string Card HTML.
     */
    public static function render_card( $post_id, $date_position = 'default' ) {
        $title      = get_the_title( $post_id );
        $url        = (string) get_post_meta( $post_id, '_event_url', true );
        $image      = (string) get_post_meta( $post_id, '_event_image', true );
        $date       = (string) get_post_meta( $post_id, '_event_formatted_date', true );
        $range      = (string) get_post_meta( $post_id, '_event_time_range', true );
        $type       = (string) get_post_meta( $post_id, '_event_type', true );
        $badge      = (string) get_post_meta( $post_id, '_event_tag_name', true );
        $button     = (string) get_post_meta( $post_id, '_event_button_text', true );
        $event_lang = (string) get_post_meta( $post_id, '_event_language', true );
        $start      = TEM_Helpers::parse_dt( (string) get_post_meta( $post_id, '_event_start_datetime', true ) );
        $products   = TEM_Helpers::get_list( $post_id, '_event_products' );
        $techs      = TEM_Helpers::get_list( $post_id, '_event_technologies' );
        $inds       = TEM_Helpers::get_list( $post_id, '_event_industries' );
        $meas       = TEM_Helpers::get_list( $post_id, '_event_measurements' );

        if ( empty( $event_lang ) ) {
            $event_lang = TEM_Helpers::get_current_language();
        }
        $is_fr = ( 'fr' === $event_lang );

        if ( '' === $button ) {
            $button = TEM_Helpers::default_button_text( $type, $event_lang );
        }
        $is_recorded = ( 'recorded-webinar' === $type );
        $btn_class   = $is_recorded ? 'tem-btn--watch' : 'tem-btn--book';

        $lbl_products = $is_fr ? 'Produits:' : esc_html__( 'Products:', 'technocid-events-manager' );
        $lbl_techs    = $is_fr ? 'Technologies:' : esc_html__( 'Technologies:', 'technocid-events-manager' );
        $lbl_inds     = $is_fr ? 'Industries:' : esc_html__( 'Industries:', 'technocid-events-manager' );
        $lbl_meas     = $is_fr ? 'Types de mesure:' : esc_html__( 'Measurement types:', 'technocid-events-manager' );

        $event_lang_label = '';
        if ( 'fr' === $event_lang ) {
            $event_lang_label = $is_fr ? 'French' : 'Français';
        } elseif ( 'en' === $event_lang ) {
            $event_lang_label = 'English';
        }

        // Build Date & Time HTML snippet
        $when_html = '';
        if ( $is_recorded ) {
            $rec_date = $date;
            if ( $start ) {
                $rec_date = wp_date( 'j F Y', $start->getTimestamp(), TEM_Helpers::tz() );
            }
            $when_html .= '<div class="tem-meta-when">';
            $when_html .= '<div class="tem-recorded-date">' . esc_html( $rec_date );
            if ( '' !== $event_lang_label ) {
                $when_html .= ' <span class="tem-sep">|</span> ' . esc_html( $event_lang_label );
            }
            $when_html .= '</div></div>';
        } else {
            if ( '' !== $date || '' !== $range ) {
                $when_html .= '<div class="tem-meta-when">';
                if ( '' !== $date ) {
                    $when_html .= '<div class="tem-date-large">' . esc_html( $date ) . '</div>';
                }
                if ( '' !== $range || '' !== $event_lang_label ) {
                    $when_html .= '<div class="tem-time-sub">';
                    if ( '' !== $range ) {
                        $when_html .= '<span>' . esc_html( $range ) . '</span>';
                    }
                    if ( '' !== $event_lang_label ) {
                        $when_html .= '<span class="tem-lang-tag">' . esc_html( $event_lang_label ) . '</span>';
                    }
                    $when_html .= '</div>';
                }
                $when_html .= '</div>';
            }
        }

        $is_date_top  = ( 'top' === $date_position );
        $card_classes = 'tem-card' . ( $is_date_top ? ' tem-card--date-top' : '' );

        $html = '<article class="' . esc_attr( $card_classes ) . '">';

        // If date is requested to be displayed above image
        if ( $is_date_top && '' !== $when_html ) {
            $html .= $when_html;
        }

        $fallback_image = Technocid_Events_Manager::DEFAULT_FALLBACK_IMAGE;
        $img_src        = ! empty( $image ) ? $image : $fallback_image;

        $html .= '<div class="tem-card-header">';
        if ( '' !== $badge ) {
            $html .= '<span class="tem-badge-pill">' . esc_html( $badge ) . '</span>';
        }
        $html .= '<a class="tem-image-link" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( $title ) . '">';
        $html .= '<img src="' . esc_url( $img_src ) . '" alt="' . esc_attr( $title ) . '" loading="lazy" decoding="async" />';
        $html .= '</a>';
        $html .= '</div>';

        $html .= '<div class="tem-card-body">';

        if ( ! $is_date_top && '' !== $when_html ) {
            $html .= $when_html;
        }

        $html .= '<h3 class="tem-title">';
        $html .= '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $title ) . '</a>';
        $html .= '</h3>';

        $html .= '<div class="tem-specs">';

        if ( ! empty( $products ) ) {
            $html .= '<div class="tem-spec-group">';
            $html .= '<span class="tem-spec-label">' . esc_html( $lbl_products ) . '</span>';
            $html .= '<ul class="tem-spec-list">';
            foreach ( $products as $item ) {
                $html .= '<li>' . esc_html( $item ) . '</li>';
            }
            $html .= '</ul></div>';
        }

        if ( ! empty( $techs ) ) {
            $html .= '<div class="tem-spec-group">';
            $html .= '<span class="tem-spec-label">' . esc_html( $lbl_techs ) . '</span>';
            $html .= '<ul class="tem-spec-list">';
            foreach ( $techs as $item ) {
                $html .= '<li>' . esc_html( $item ) . '</li>';
            }
            $html .= '</ul></div>';
        }

        if ( ! empty( $inds ) ) {
            $html .= '<div class="tem-spec-group">';
            $html .= '<span class="tem-spec-label">' . esc_html( $lbl_inds ) . '</span>';
            $html .= '<ul class="tem-spec-list">';
            foreach ( $inds as $item ) {
                $html .= '<li>' . esc_html( $item ) . '</li>';
            }
            $html .= '</ul></div>';
        }

        if ( ! empty( $meas ) ) {
            $html .= '<div class="tem-spec-group">';
            $html .= '<span class="tem-spec-label">' . esc_html( $lbl_meas ) . '</span>';
            $html .= '<ul class="tem-spec-list">';
            foreach ( $meas as $item ) {
                $html .= '<li>' . esc_html( $item ) . '</li>';
            }
            $html .= '</ul></div>';
        }

        $html .= '</div>';

        $html .= '<div class="tem-card-footer">';
        $html .= '<a class="tem-btn ' . esc_attr( $btn_class ) . '" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $button ) . '</a>';
        $html .= '</div>';

        $html .= '</div>';
        $html .= '</article>';

        return $html;
    }
}
