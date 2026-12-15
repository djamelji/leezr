<?php

namespace Tests\Feature;

use App\Core\Documents\DocumentTemplate;
use App\Core\Documents\Services\DocumentPdfGenerator;
use App\Core\Documents\Services\HtmlSanitizer;
use Tests\TestCase;

/**
 * MF-5 — document PDFs : the header and the footer repeat on every page without overlapping the text, and a
 * raster image embedded in a template (a logo) survives the server sanitiser while any other data: URL does not.
 */
class Mf5DocumentPdfLayoutTest extends TestCase
{
    private function template(string $header, string $body, string $footer): DocumentTemplate
    {
        return new DocumentTemplate(['header_html' => $header, 'body_html' => $body, 'footer_html' => $footer, 'paper_size' => 'a4', 'paper_orientation' => 'portrait']);
    }

    public function test_header_and_footer_are_fixed_page_regions_placed_before_the_flow(): void
    {
        $html = app(DocumentPdfGenerator::class)->renderHtml($this->template('<p>ACME Transports</p>', '<p>Corps</p>', '<p>Page de pied</p>'), []);

        $this->assertMatchesRegularExpression('/\.header \{ position: fixed; top: -30mm;/', $html);
        $this->assertMatchesRegularExpression('/\.footer \{ position: fixed; bottom: -20mm;/', $html);
        $this->assertStringContainsString('@page { margin: 38mm 15mm 28mm 15mm; }', $html, 'room is reserved for both regions');
        $this->assertLessThan(strpos($html, '<div class="body">'), strpos($html, '<div class="header">'), 'dompdf repeats fixed blocks placed before the flow');
        $this->assertLessThan(strpos($html, '<div class="body">'), strpos($html, '<div class="footer">'));
    }

    public function test_a_template_without_header_or_footer_keeps_plain_margins(): void
    {
        $html = app(DocumentPdfGenerator::class)->renderHtml($this->template('', '<p>Corps</p>', '  '), []);

        $this->assertStringContainsString('@page { margin: 20mm 15mm 20mm 15mm; }', $html);
        $this->assertStringNotContainsString('<div class="header">', $html);
        $this->assertStringNotContainsString('<div class="footer">', $html);
    }

    public function test_a_long_document_renders_on_several_pages(): void
    {
        $body = str_repeat('<p>Article — le salarié exerce ses fonctions conformément au présent contrat et aux usages de la profession.</p>', 220);
        $pdf = app(DocumentPdfGenerator::class)->renderPdf($this->template('<p>ACME Transports</p>', $body, '<p>Contrat de travail</p>'), []);

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(2, preg_match_all('#/Type\s*/Page[^s]#', $pdf));
    }

    public function test_sanitiser_keeps_an_embedded_raster_logo_and_drops_other_data_urls(): void
    {
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
        $out = HtmlSanitizer::sanitize('<p><img src="'.$png.'" alt="logo"></p>'
            .'<img src="data:image/svg+xml;base64,PHN2Zz48c2NyaXB0Pg==">'
            .'<a href="data:text/html;base64,PHNjcmlwdD4=">x</a>'
            .'<img src="https://tracker.example/p.gif">'
            .'<table><thead><tr><th>Poste</th></tr></thead><tbody><tr><td>Livreur</td></tr></tbody></table>');

        $this->assertStringContainsString('src="'.$png.'"', $out, 'a raster logo stays');
        $this->assertStringNotContainsString('svg+xml', $out, 'SVG data is never kept');
        $this->assertStringNotContainsString('data:text/html', $out);
        $this->assertStringNotContainsString('tracker.example', $out, 'external resources stay removed');
        $this->assertStringContainsString('<thead><tr><th>Poste</th></tr></thead>', $out, 'tables are kept whole');
    }

    public function test_a_clause_saved_by_the_editor_renders_like_the_hand_written_template(): void
    {
        $hand = '{{#if contract.contract_type == cdd}}<h1>CDD</h1>{{else}}<h1>CDI</h1>{{/if}}<p>Entre {{ company.name }}</p>';
        $editor = '<p><span data-clause="#if contract.contract_type == cdd" class="lz-doc-clause">{{#if contract.contract_type == cdd}}</span></p>'
            .'<h1>CDD</h1><p><span data-clause="else" class="lz-doc-clause">{{else}}</span></p><h1>CDI</h1>'
            .'<p><span data-clause="/if" class="lz-doc-clause">{{/if}}</span></p><p>Entre <span data-field="company.name">{{ company.name }}</span></p>';
        $gen = app(DocumentPdfGenerator::class);
        $vars = ['contract.contract_type' => 'cdd', 'company.name' => 'ACME'];

        foreach (['cdd', 'cdi'] as $type) {
            $vars['contract.contract_type'] = $type;
            $a = $gen->substituteVariables($hand, $vars);
            $b = strip_tags($gen->substituteVariables($editor, $vars), '<h1><p>');
            $this->assertSame($a, $b, "same document for a {$type}");
            $this->assertStringNotContainsString('<p></p>', $gen->substituteVariables($editor, $vars), 'no empty paragraph left by a marker');
        }
    }
}
