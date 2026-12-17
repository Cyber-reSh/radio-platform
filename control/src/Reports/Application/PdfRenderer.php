<?php

declare(strict_types=1);

namespace App\Reports\Application;

use App\Reports\Domain\StationBranding;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;

/**
 * Setzt die Mediadaten als PDF (A4, Seitenzahlen unten rechts). Schrift ist DejaVu Sans aus Dompdf, damit Umlaute ohne
 * zusätzliche Schriftdateien stimmen; Bilder kommen nur als data-URI, Dompdf lädt nichts aus dem Netz.
 */
final readonly class PdfRenderer
{
    public function __construct(
        private Environment $twig,
        #[Autowire('%kernel.cache_dir%/dompdf')]
        private string $cacheDir,
    ) {
    }

    /** @param array<string, mixed> $report aus MediaReport::build() */
    public function render(array $report, ?StationBranding $branding): string
    {
        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0o775, true);
        }
        $sections = \is_array($report['sections'] ?? null) ? $report['sections'] : [];
        foreach ($sections as $i => $section) {
            if (\is_array($section)) {
                $sections[$i]['chart_uri'] = \is_string($section['chart'] ?? null) ? SvgChart::dataUri($section['chart']) : null;
            }
        }
        $report['sections'] = $sections;
        $html = $this->twig->render('reports/media.html.twig', ['report' => $report, 'logo' => self::logoUri($branding), 'pdf' => true]);
        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setFontCache($this->cacheDir);
        $options->setTempDir($this->cacheDir);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans') ?? throw new \RuntimeException('Dompdf findet die Schrift DejaVu Sans nicht. Prüfe, ob das Paket dompdf/dompdf vollständig installiert ist.');
        $canvas->page_text($canvas->get_width() - 120, $canvas->get_height() - 28, 'Seite {PAGE_NUM} von {PAGE_COUNT}', $font, 8, [0.37, 0.37, 0.37]);

        return (string) $dompdf->output();
    }

    public static function logoUri(?StationBranding $branding): ?string
    {
        $logo = $branding?->logo();
        if ($branding === null || $logo === null || $branding->logoType() === null) {
            return null;
        }

        return 'data:'.$branding->logoType().';base64,'.base64_encode($logo);
    }
}
