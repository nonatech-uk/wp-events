<?php
/**
 * SEO for single events, through Yoast SEO's filters.
 *
 * It does three things:
 * - Adds the event date to the title and og:title, because recurring
 *   events ("Planning Committee Meeting") would otherwise share one title.
 * - Builds a meta description from the date, time and location when the
 *   event has no hand-written one.
 * - Adds a schema.org Event node to Yoast's JSON-LD graph.
 *
 * If Yoast is not active, none of these filters ever fires, so this is a no-op.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Parish_Events_SEO {

    /** Venues that share the village hall site address. */
    const HALL_ADDRESS = array(
        '@type'           => 'PostalAddress',
        'streetAddress'   => 'The Street',
        'addressLocality' => 'Albury',
        'addressRegion'   => 'Surrey',
        'postalCode'      => 'GU5 9AD',
        'addressCountry'  => 'GB',
    );

    public function init() {
        add_filter('wpseo_title', array($this, 'filter_title'), 20);
        add_filter('wpseo_opengraph_title', array($this, 'filter_title'), 20);
        add_filter('wpseo_metadesc', array($this, 'filter_description'), 20);
        add_filter('wpseo_opengraph_desc', array($this, 'filter_description'), 20);
        add_filter('wpseo_schema_graph', array($this, 'filter_graph'), 20, 2);
    }

    /** The current event post, or null when the request isn't a single event. */
    private function current_event() {
        if (!is_singular('parish_event')) {
            return null;
        }
        $post = get_queried_object();
        return ($post instanceof WP_Post) ? $post : null;
    }

    /** Event start as a DateTimeImmutable in the site timezone, or null. */
    private function start(WP_Post $post) {
        $date = get_post_meta($post->ID, '_parish_event_date', true);
        if (!$date || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }
        $time = get_post_meta($post->ID, '_parish_event_time', true);
        $dt = DateTimeImmutable::createFromFormat(
            'Y-m-d H:i',
            $date . ' ' . ($this->valid_time($time) ? $time : '00:00'),
            wp_timezone()
        );
        return $dt ?: null;
    }

    private function valid_time($t) {
        return is_string($t) && preg_match('/^\d{2}:\d{2}$/', $t);
    }

    /** "12 January 2026" (localised by wp_date). */
    private function date_label(WP_Post $post) {
        $start = $this->start($post);
        return $start ? wp_date('j F Y', $start->getTimestamp()) : '';
    }

    private function is_cancelled(WP_Post $post) {
        return (bool) get_post_meta($post->ID, '_parish_event_cancelled', true);
    }

    public function filter_title($title) {
        $post = $this->current_event();
        if (!$post || !is_string($title) || $title === '') {
            return $title;
        }
        $label = $this->date_label($post);
        if (!$label || strpos($title, $label) !== false) {
            return $title;
        }
        // Yoast uses the raw post title, but get_the_title() texturizes it
        // (" - " becomes an en dash), so try both forms.
        $pos = false;
        $candidates = array(
            $post->post_title,
            html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8'),
        );
        foreach ($candidates as $name) {
            if ($name !== '' && ($pos = strpos($title, $name)) !== false) {
                break;
            }
        }
        if ($pos === false) {
            return $title;
        }
        // Insert the date right after the event name, ahead of the site-name suffix.
        $insert = ' – ' . $label;
        return substr($title, 0, $pos + strlen($name)) . $insert . substr($title, $pos + strlen($name));
    }

    public function filter_description($desc) {
        $post = $this->current_event();
        if (!$post) {
            return $desc;
        }
        // A hand-written Yoast description wins.
        if (get_post_meta($post->ID, '_yoast_wpseo_metadesc', true)) {
            return $desc;
        }
        return $this->build_description($post);
    }

    private function build_description(WP_Post $post) {
        $start = $this->start($post);
        $name  = wp_strip_all_tags(get_the_title($post));
        if (!$start) {
            return wp_trim_words(wp_strip_all_tags(strip_shortcodes($post->post_content)), 25, '…');
        }
        $time = get_post_meta($post->ID, '_parish_event_time', true);
        $loc  = trim((string) get_post_meta($post->ID, '_parish_event_location', true));

        $s = $name . ' on ' . wp_date('l j F Y', $start->getTimestamp());
        if ($this->valid_time($time)) {
            $s .= ' at ' . wp_date('g:ia', $start->getTimestamp());
        }
        if ($loc !== '') {
            $s .= ', ' . $loc . (stripos($loc, 'albury') === false ? ', Albury' : '');
        }
        $s .= '.';
        if ($this->is_cancelled($post)) {
            $s = 'CANCELLED: ' . $s;
        }

        $body = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags(strip_shortcodes($post->post_content))));
        if ($body !== '') {
            $room = 155 - mb_strlen($s) - 1;
            if ($room > 30) {
                $s .= ' ' . (mb_strlen($body) > $room ? rtrim(mb_substr($body, 0, $room - 1)) . '…' : $body);
            }
        }
        return $s;
    }

    /** Return the ISO 8601 date-time when the time is known, otherwise the date alone. */
    private function iso($date, $time) {
        if (!$date || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }
        if (!$this->valid_time($time)) {
            return $date;
        }
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $date . ' ' . $time, wp_timezone());
        return $dt ? $dt->format('c') : $date;
    }

    public function filter_graph($graph, $context) {
        $post = $this->current_event();
        if (!$post || !is_array($graph)) {
            return $graph;
        }
        $date     = get_post_meta($post->ID, '_parish_event_date', true);
        $time     = get_post_meta($post->ID, '_parish_event_time', true);
        $end_date = get_post_meta($post->ID, '_parish_event_end_date', true) ?: $date;
        $end_time = get_post_meta($post->ID, '_parish_event_end_time', true);
        $loc      = trim((string) get_post_meta($post->ID, '_parish_event_location', true));

        $start_iso = $this->iso($date, $time);
        // Google requires both startDate and location, so leave the node out
        // rather than invent a value.
        if (!$start_iso || $loc === '') {
            return $graph;
        }

        $url = get_permalink($post);
        $place = array('@type' => 'Place', 'name' => $loc);
        if (preg_match('/memorial library|village hall/i', $loc)) {
            $place['name']    = $loc . ', Albury';
            $place['address'] = self::HALL_ADDRESS;
        } else {
            $place['address'] = $loc;
        }

        $node = array(
            '@type'               => 'Event',
            '@id'                 => $url . '#event',
            'name'                => wp_strip_all_tags(get_the_title($post)),
            'url'                 => $url,
            'startDate'           => $start_iso,
            'eventStatus'         => $this->is_cancelled($post)
                ? 'https://schema.org/EventCancelled'
                : 'https://schema.org/EventScheduled',
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
            'location'            => $place,
            'description'         => $this->build_description($post),
        );

        $end_iso = $this->iso($end_date, $end_time);
        if ($end_iso && $this->valid_time($end_time)) {
            $node['endDate'] = $end_iso;
        }

        if (is_object($context) && !empty($context->site_url)) {
            $org = array('@id' => trailingslashit($context->site_url) . '#organization');
            $node['organizer'] = $org;
        }
        if (is_object($context) && !empty($context->main_schema_id)) {
            $node['mainEntityOfPage'] = array('@id' => $context->main_schema_id);
        }

        $thumb = get_the_post_thumbnail_url($post, 'full');
        if ($thumb) {
            $node['image'] = array($thumb);
        }

        $graph[] = $node;
        return $graph;
    }
}
