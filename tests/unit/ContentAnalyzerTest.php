<?php
/**
 * Unit tests for the Content_Analyzer class.
 */

use PHPUnit\Framework\TestCase;
use JAT_Search_Intel\Content_Analyzer;

class ContentAnalyzerTest extends TestCase {

    private Content_Analyzer $analyzer;

    protected function setUp(): void {
        global $si_test_state;
        $si_test_state['post_meta']  = [];
        $si_test_state['transients'] = [];
        $si_test_state['posts']      = [
            1 => [
                'ID'           => 1,
                'post_title'   => 'Test Post About SEO',
                'post_content' => '<p>This is a comprehensive post about search engine optimization and best practices.</p>',
                'post_excerpt' => '',
                'post_author'  => 1,
                'post_type'    => 'post',
            ],
        ];

        $this->analyzer = new Content_Analyzer( [
            'enable_seo'         => true,
            'enabled_post_types' => [ 'post', 'page' ],
        ] );
    }

    // ── Basic analyze return structure ───────────────────────────────────

    public function test_analyze_returns_expected_keys(): void {
        $result = $this->analyzer->analyze( 1, '<p>Hello world</p>', 'Test Title', 'seo', 'A test description.' );

        $this->assertArrayHasKey( 'seo_score', $result );
        $this->assertArrayHasKey( 'aeo_score', $result );
        $this->assertArrayHasKey( 'geo_score', $result );
        $this->assertArrayHasKey( 'readability', $result );
        $this->assertArrayHasKey( 'word_count', $result );
        $this->assertArrayHasKey( 'content_checks', $result );
    }

    public function test_external_links_count_as_citations(): void {
        $html = '<p>See <a href="https://docs.ollama.com/api">the docs</a>, <a href="https://www.nist.gov/x">NIST</a>, '
            . '<a href="https://nist.gov/y">again</a> and <a href="' . home_url( '/about/' ) . '">about</a>.</p>';
        $this->assertSame( 2, Content_Analyzer::external_source_count( $html ) );
        $this->assertSame( 0, Content_Analyzer::external_source_count( '<p>No links.</p>' ) );

        $labels = array_column( $this->analyzer->analyze( 1, $html, 'T', '', 'd' )['geo_score']['checks'], 'label' );
        $this->assertContains( 'Content includes source citations', $labels );

        $one = '<p>Only <a href="https://docs.ollama.com/api">one source</a>.</p>';
        $this->assertNotContains( 'Content includes source citations', array_column( $this->analyzer->analyze( 1, $one, 'T', '', 'd' )['geo_score']['checks'], 'label' ) );
    }

    public function test_first_paragraph_skips_empty_paragraphs(): void {
        $html = '<p class="subtitle"></p><p>&nbsp;</p><p>Cybersecurity consulting is <strong>hands-on</strong> work.</p><p>Later.</p>';
        $this->assertSame( 'Cybersecurity consulting is hands-on work.', Content_Analyzer::first_paragraph( str_replace( '&nbsp;', '', $html ) ) );
        $this->assertSame( '', Content_Analyzer::first_paragraph( '<div>No paragraphs</div>' ) );
        $this->assertSame( 'Cybersecurity consulting is hands-on security work by the hour.', Content_Analyzer::first_paragraph( '<p>Security</p><p>Hardening + audits</p><p>Cybersecurity consulting is hands-on security work by the hour.</p>' ) );
        $this->assertSame( 'Just a label', Content_Analyzer::first_paragraph( '<p></p><p>Just a label</p><p>Short too</p>' ) );

        $result = $this->analyzer->analyze( 1, '<p></p><p>Cybersecurity consulting by the hour. ' . str_repeat( 'More words here. ', 30 ) . '</p>', 'Cybersecurity consulting', 'cybersecurity consulting', 'd' );
        $this->assertContains( 'Focus keyword in first paragraph', array_column( $result['seo_score']['checks'], 'label' ) );
        $this->assertTrue( $result['keyword_data']['in_first_para'] );
    }

    public function test_featured_image_with_alt_counts_as_an_image(): void {
        global $si_test_state;
        $content = '<p>' . str_repeat( 'Plain words about a project. ', 80 ) . '</p>';
        $labels  = static function ( array $result ): array {
            return array_column( $result['seo_score']['checks'], 'label' );
        };

        $this->assertContains( 'Add images to make content more engaging', $labels( $this->analyzer->analyze( 1, $content, 'T', 'k', 'd' ) ) );

        $si_test_state['post_meta'][1]['_thumbnail_id']             = 50;
        $si_test_state['post_meta'][50]['_wp_attachment_image_alt'] = 'The dashboard';
        $this->assertContains( 'Featured image has alt text', $labels( $this->analyzer->analyze( 1, $content, 'T', 'k', 'd' ) ) );

        $si_test_state['post_meta'][50]['_wp_attachment_image_alt'] = '';
        $this->assertContains( 'Add images to make content more engaging', $labels( $this->analyzer->analyze( 1, $content, 'T', 'k', 'd' ) ) );
    }

    public function test_analyze_scores_are_integers(): void {
        $result = $this->analyzer->analyze( 1, '<p>Hello world</p>', 'Test', 'keyword', 'desc' );

        $this->assertIsInt( $result['seo_score']['score'] );
        $this->assertIsInt( $result['aeo_score']['score'] );
        $this->assertIsInt( $result['geo_score']['score'] );
    }

    public function test_analyze_scores_are_between_0_and_100(): void {
        $result = $this->analyzer->analyze( 1, '<p>Hello world</p>', 'Test', 'keyword', 'desc' );

        $this->assertGreaterThanOrEqual( 0, $result['seo_score']['score'] );
        $this->assertLessThanOrEqual( 100, $result['seo_score']['score'] );
        $this->assertGreaterThanOrEqual( 0, $result['aeo_score']['score'] );
        $this->assertLessThanOrEqual( 100, $result['aeo_score']['score'] );
        $this->assertGreaterThanOrEqual( 0, $result['geo_score']['score'] );
        $this->assertLessThanOrEqual( 100, $result['geo_score']['score'] );
    }

    // ── SEO scoring ─────────────────────────────────────────────────────

    public function test_seo_score_has_checks(): void {
        $result = $this->analyzer->analyze( 1, '<p>Keyword in content</p>', 'Title', 'keyword', 'Description' );

        $this->assertArrayHasKey( 'checks', $result['seo_score'] );
        $this->assertIsArray( $result['seo_score']['checks'] );
        $this->assertNotEmpty( $result['seo_score']['checks'] );
    }

    public function test_seo_score_increases_with_keyword_in_title(): void {
        $without = $this->analyzer->analyze( 1, '<p>Hello world</p>', 'No Match', 'seo', 'desc' );
        $with    = $this->analyzer->analyze( 1, '<p>Hello world</p>', 'Best SEO Guide', 'seo', 'desc' );

        $this->assertGreaterThan( $without['seo_score']['score'], $with['seo_score']['score'] );
    }

    public function test_seo_checks_flag_missing_description(): void {
        $result = $this->analyzer->analyze( 1, '<p>Some content</p>', 'Title', 'keyword', '' );

        $no_desc = array_filter( $result['seo_score']['checks'], function ( $check ) {
            return ! $check['pass'] && stripos( $check['label'], 'description' ) !== false;
        } );

        $this->assertNotEmpty( $no_desc );
    }

    public function test_seo_checks_pass_good_description_length(): void {
        $desc   = str_repeat( 'A good meta description ', 6 ); // ~144 chars
        $result = $this->analyzer->analyze( 1, '<p>content</p>', 'Title', 'kw', $desc );

        $desc_check = array_filter( $result['seo_score']['checks'], function ( $check ) {
            return $check['pass'] && stripos( $check['label'], 'description' ) !== false;
        } );

        $this->assertNotEmpty( $desc_check );
    }

    public function test_seo_checks_flag_short_title(): void {
        $result = $this->analyzer->analyze( 1, '<p>Content</p>', 'Hi', 'kw', 'desc' );

        $title_check = array_filter( $result['seo_score']['checks'], function ( $check ) {
            return ! $check['pass'] && stripos( $check['label'], 'title' ) !== false;
        } );

        $this->assertNotEmpty( $title_check );
    }

    public function test_seo_checks_flag_low_word_count(): void {
        $result = $this->analyzer->analyze( 1, '<p>Short.</p>', 'Title', 'kw', 'desc' );

        $wc_check = array_filter( $result['seo_score']['checks'], function ( $check ) {
            return ! $check['pass'] && stripos( $check['label'], 'words' ) !== false;
        } );

        $this->assertNotEmpty( $wc_check );
    }

    // ── Readability ─────────────────────────────────────────────────────

    public function test_readability_returns_score_and_details(): void {
        $content = str_repeat( 'The cat sat on the mat. ', 50 );
        $result  = $this->analyzer->get_readability_score( $content );

        $this->assertArrayHasKey( 'score', $result );
        $this->assertArrayHasKey( 'grade', $result );
        $this->assertArrayHasKey( 'label', $result );
        $this->assertArrayHasKey( 'avg_sentence_len', $result );
    }

    public function test_readability_score_within_range(): void {
        $content = str_repeat( 'Simple words in a simple sentence. ', 20 );
        $result  = $this->analyzer->get_readability_score( $content );

        $this->assertGreaterThanOrEqual( 0, $result['score'] );
        $this->assertLessThanOrEqual( 100, $result['score'] );
    }

    public function test_readability_empty_content_returns_zero(): void {
        $result = $this->analyzer->get_readability_score( '' );

        $this->assertEquals( 0, $result['score'] );
    }

    public function test_keyword_with_apostrophe_matches_curly_quotes_in_content(): void {
        $content = '<p>God&#8217;s Eye Lite is a free live world map that runs in your browser and shows satellites, earthquakes and weather.</p>';

        $results = $this->analyzer->analyze( 0, $content, "God’s Eye Lite: Live World Map", "God's Eye Lite", 'God’s Eye Lite shows live data on a 3D globe.' );

        $this->assertSame( 1, $results['keyword_data']['occurrences'] );
        $this->assertTrue( $results['keyword_data']['in_title'] );
        $this->assertTrue( $results['keyword_data']['in_description'] );
        $this->assertTrue( $results['keyword_data']['in_first_para'] );
    }

    public function test_straight_quotes_leaves_markup_alone(): void {
        $this->assertSame( '<a href="/x">It\'s "here"</a>', Content_Analyzer::straight_quotes( '<a href="/x">It&#8217;s “here”</a>' ) );
    }

    public function test_readability_text_ends_sentences_at_blocks(): void {
        $html = '<h2>Features</h2><ul><li>Offline maps</li><li>Solar power.</li></ul><p>It runs anywhere</p>';

        $this->assertSame( 'Features. Offline maps. Solar power. It runs anywhere.', Content_Analyzer::readability_text( $html ) );
    }

    public function test_readability_text_drops_code_and_empty_blocks(): void {
        $html = '<p>Run the command.</p><pre><code>npm install --save some-really-long-package-name</code></pre><p></p><p>Done.</p>';

        $this->assertSame( 'Run the command. Done.', Content_Analyzer::readability_text( $html ) );
    }

    public function test_full_stops_inside_numbers_and_domains_are_not_sentence_ends(): void {
        $result = $this->analyzer->get_readability_score( 'Version 3.8.34 is on example.com now. Get it today.' );

        $this->assertSame( 2, $result['sentence_count'] );
    }

    public function test_list_page_is_not_scored_as_one_sentence(): void {
        $items = str_repeat( '<li>Fast pages for local shops</li>', 12 );
        $text  = Content_Analyzer::readability_text( '<h2>What you get</h2><ul>' . $items . '</ul>' );
        $score = $this->analyzer->get_readability_score( $text );

        $this->assertSame( 13, $score['sentence_count'] );
        $this->assertGreaterThan( 60, $score['score'] );
    }

    // ── Word count ──────────────────────────────────────────────────────

    public function test_word_count_strips_html(): void {
        $content = '<p>One <strong>two</strong> three <a href="#">four</a> five.</p>';
        $result  = $this->analyzer->analyze( 1, $content, 'Title', 'kw', 'desc' );

        $this->assertEquals( 5, $result['word_count'] );
    }

    public function test_word_count_empty_content_is_zero(): void {
        $result = $this->analyzer->analyze( 1, '', 'Title', 'kw', 'desc' );

        $this->assertEquals( 0, $result['word_count'] );
    }

    // ── Content checks ──────────────────────────────────────────────────

    public function test_content_checks_is_array(): void {
        $result = $this->analyzer->analyze( 1, '<p>Content</p>', 'Title', 'kw', 'desc' );

        $this->assertIsArray( $result['content_checks'] );
    }

    public function test_content_checks_have_label_and_pass(): void {
        $content = '<h1>Title</h1><p>' . str_repeat( 'Word ', 100 ) . '</p>';
        $result  = $this->analyzer->analyze( 1, $content, 'Title', 'kw', 'desc' );

        foreach ( $result['content_checks'] as $check ) {
            $this->assertArrayHasKey( 'pass', $check );
            $this->assertArrayHasKey( 'label', $check );
        }
    }

    // ── H1 detection ────────────────────────────────────────────────────

    public function test_h1_check_passes_with_single_h1(): void {
        $content = '<h1>My Title</h1><p>' . str_repeat( 'Word ', 100 ) . '</p>';
        $result  = $this->analyzer->analyze( 1, $content, 'Title', 'kw', 'desc' );

        $h1_check = array_filter( $result['content_checks'], function ( $c ) {
            return stripos( $c['label'], 'H1' ) !== false && $c['pass'];
        } );

        $this->assertNotEmpty( $h1_check );
    }

    public function test_h1_check_fails_with_multiple_h1(): void {
        $content = '<h1>First</h1><h1>Second</h1><p>' . str_repeat( 'Word ', 100 ) . '</p>';
        $result  = $this->analyzer->analyze( 1, $content, 'Title', 'kw', 'desc' );

        $h1_fail = array_filter( $result['content_checks'], function ( $c ) {
            return stripos( $c['label'], 'H1' ) !== false && ! $c['pass'];
        } );

        $this->assertNotEmpty( $h1_fail );
    }

    // ── Internal links ──────────────────────────────────────────────────

    public function test_internal_links_check_fails_with_none(): void {
        $content = '<p>' . str_repeat( 'Word ', 200 ) . '</p>';
        $result  = $this->analyzer->analyze( 1, $content, 'Title', 'kw', 'desc' );

        $link_check = array_filter( $result['content_checks'], function ( $c ) {
            return stripos( $c['label'], 'internal' ) !== false && ! $c['pass'];
        } );

        $this->assertNotEmpty( $link_check );
    }

    // ── Social metadata check ───────────────────────────────────────────

    public function test_social_check_fails_when_no_social_meta(): void {
        $content = '<p>' . str_repeat( 'Word ', 100 ) . '</p>';
        $result  = $this->analyzer->analyze( 1, $content, 'Title', 'kw', 'desc' );

        $social_check = array_filter( $result['content_checks'], function ( $c ) {
            return stripos( $c['label'], 'social' ) !== false || stripos( $c['label'], 'Social' ) !== false;
        } );

        // Should fail since no social meta is set
        $failing = array_filter( $social_check, function ( $c ) {
            return ! $c['pass'];
        } );

        $this->assertNotEmpty( $failing );
    }

    public function test_social_check_passes_when_all_set(): void {
        global $si_test_state;
        $si_test_state['post_meta'][1]['_jat_search_intel_social_title']       = 'Social Title';
        $si_test_state['post_meta'][1]['_jat_search_intel_social_description'] = 'Social Desc';
        $si_test_state['post_meta'][1]['_jat_search_intel_social_image']       = 'https://example.com/img.jpg';

        $content = '<p>' . str_repeat( 'Word ', 100 ) . '</p>';
        $result  = $this->analyzer->analyze( 1, $content, 'Title', 'kw', 'desc' );

        $social_pass = array_filter( $result['content_checks'], function ( $c ) {
            return ( stripos( $c['label'], 'social' ) !== false || stripos( $c['label'], 'Social' ) !== false ) && $c['pass'];
        } );

        $this->assertNotEmpty( $social_pass );
    }

    // ── Secondary keywords ──────────────────────────────────────────────

    public function test_secondary_keyword_check_when_present(): void {
        global $si_test_state;
        $si_test_state['post_meta'][1]['_jat_search_intel_secondary_keywords'] = 'optimization, ranking';

        $content = '<p>Search engine optimization helps improve your ranking in results.</p>';
        $result  = $this->analyzer->analyze( 1, $content, 'Title', 'seo', 'desc' );

        $kw_check = array_filter( $result['content_checks'], function ( $c ) {
            return stripos( $c['label'], 'secondary' ) !== false && $c['pass'];
        } );

        $this->assertNotEmpty( $kw_check );
    }

    // ── AEO scoring ─────────────────────────────────────────────────────

    public function test_aeo_score_increases_with_question_headings(): void {
        $plain    = '<p>' . str_repeat( 'Word ', 100 ) . '</p>';
        $with_faq = '<h2>What is SEO?</h2><p>SEO is optimization.</p><h2>Why does it matter?</h2><p>It matters because visibility.</p>';

        $score_plain = $this->analyzer->analyze( 1, $plain, 'Title', 'kw', 'desc' );
        $score_faq   = $this->analyzer->analyze( 1, $with_faq, 'Title', 'kw', 'desc' );

        $this->assertGreaterThan( $score_plain['aeo_score']['score'], $score_faq['aeo_score']['score'] );
    }

    // ── GEO scoring ─────────────────────────────────────────────────────

    public function test_geo_score_increases_with_entities(): void {
        global $si_test_state;

        $content = '<p>' . str_repeat( 'Word ', 500 ) . '</p>';

        $si_test_state['post_meta'][1]['_jat_search_intel_entities'] = [];
        $score_no_entities = $this->analyzer->analyze( 1, $content, 'Title', 'kw', 'desc' );

        $si_test_state['post_meta'][1]['_jat_search_intel_entities'] = [
            [ 'name' => 'Google', 'type' => 'Organization', 'url' => '' ],
            [ 'name' => 'SEO', 'type' => 'Thing', 'url' => '' ],
            [ 'name' => 'Web', 'type' => 'Thing', 'url' => '' ],
        ];
        $score_with_entities = $this->analyzer->analyze( 1, $content, 'Title', 'kw', 'desc' );

        $this->assertGreaterThan( $score_no_entities['geo_score']['score'], $score_with_entities['geo_score']['score'] );
    }

    public function test_geo_score_increases_with_ai_summary(): void {
        global $si_test_state;

        $content = '<p>' . str_repeat( 'Word ', 500 ) . '</p>';

        $si_test_state['post_meta'][1]['_jat_search_intel_ai_summary'] = '';
        $no_summary = $this->analyzer->analyze( 1, $content, 'Title', 'kw', 'desc' );

        $si_test_state['post_meta'][1]['_jat_search_intel_ai_summary'] = 'This is a comprehensive AI summary of the article content for generative engines.';
        $with_summary = $this->analyzer->analyze( 1, $content, 'Title', 'kw', 'desc' );

        $this->assertGreaterThan( $no_summary['geo_score']['score'], $with_summary['geo_score']['score'] );
    }

    // ── Image alt text check ────────────────────────────────────────────

    public function test_alt_text_check_with_images(): void {
        $content = '<p>Text</p><img src="test.jpg" alt="A good image" /><img src="test2.jpg" />';
        $result  = $this->analyzer->analyze( 1, $content, 'Title', 'kw', 'desc' );

        $alt_check = array_filter( $result['content_checks'], function ( $c ) {
            return stripos( $c['label'], 'alt' ) !== false;
        } );

        $this->assertNotEmpty( $alt_check );
    }
}
