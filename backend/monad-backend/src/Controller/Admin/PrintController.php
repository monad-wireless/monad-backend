<?php

namespace App\Controller\Admin;

use App\Access\AccessPassCode;
use App\Admin\LabPages;
use App\Entity\AccessPass;
use App\Entity\LabPlacement;
use App\Repository\AccessPassRepository;
use App\Repository\BetaSignupRepository;
use App\Service\MarkerService;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\SvgWriter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Print output and downloads behind the admin login (moved from the classic EasyAdmin pages on
 * 2026-12-11): the event pass QR page and A4 poster, the marker sheet with its QR figures, and
 * the signup CSV. These are pages to print or files to save, not console pages, so they render
 * on the server, standalone, with no admin layout around them.
 */
#[IsGranted('ROLE_SUPERADMIN')]
#[Route('/admin/print', name: 'admin_print_')]
final class PrintController extends AbstractController
{
    public function __construct(private readonly string $adminTimezone)
    {
    }

    /** The QR (error correction H, as on the lab markers), its URL and the label. */
    #[Route('/passes/{code}/qr', name: 'pass_qr', methods: ['GET'], requirements: ['code' => '[a-z0-9-]{8,64}'])]
    public function passQr(string $code, AccessPassRepository $passes): Response
    {
        $pass = $this->pass($code, $passes);
        $url = AccessPassCode::url($pass->getCode());
        $svg = (new Builder(writer: new SvgWriter(), data: $url, errorCorrectionLevel: ErrorCorrectionLevel::High, size: 640, margin: 16))->build()->getString();
        $html = sprintf(
            '<!doctype html><meta charset="utf-8"><title>%1$s</title>'
            . '<style>body{font-family:system-ui,sans-serif;text-align:center;margin:24px}svg{width:min(90vw,640px);height:auto}code{font-size:14px}</style>'
            . '<h1>%1$s</h1>%2$s<p><code>%3$s</code></p><p>Open the MonadCount app and choose "Join an event", then scan this code.</p>',
            htmlspecialchars($pass->getLabel(), ENT_QUOTES),
            preg_replace('/^<\?xml[^>]*>\s*/', '', $svg),
            htmlspecialchars($url, ENT_QUOTES),
        );

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'private, no-store']);
    }

    /** The A4 event poster; the PDF is the browser's Save as PDF (`@page A4`, no margin). */
    #[Route('/passes/{code}/poster', name: 'pass_poster', methods: ['GET'], requirements: ['code' => '[a-z0-9-]{8,64}'])]
    public function passPoster(string $code, AccessPassRepository $passes): Response
    {
        $pass = $this->pass($code, $passes);
        $html = $this->renderView('admin/access_pass_poster.html.twig', [
            'pass' => $pass,
            'state' => $pass->stateAt(new \DateTimeImmutable()),
            'window' => $this->window($pass),
            'qr_svg' => self::qrSvg(AccessPassCode::url($pass->getCode())),
        ]);

        return new Response($html, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'private, no-store']);
    }

    /** One QR figure per mirrored card (a node's sticker is a fleet label, not a marker). */
    #[Route('/placements', name: 'placements', methods: ['GET'])]
    public function placements(Request $request, LabPages $lab): Response
    {
        $board = $lab->placements($request->query->getString('floor'));
        $sheet = [];
        foreach ($board['rows'] as $row) {
            if ($row['kind'] === LabPlacement::KIND_CARD) {
                $sheet[] = ['key' => $row['key'], 'room' => $row['room'], 'value' => $row['print_value'], 'verdict' => $row['verdict'], 'quests' => array_column($row['quests'], 'name')];
            }
        }

        return $this->render('print/placements.html.twig', $board + ['sheet' => $sheet]);
    }

    /**
     * The QR figure the sheet and the board embed, under the ADMIN firewall: /api/lab/markers/
     * renders the same bytes but sits behind the JWT firewall a browser session cannot pass.
     */
    #[Route('/marker/{value}.svg', name: 'marker_svg', methods: ['GET'], requirements: ['value' => '.+'])]
    public function markerSvg(string $value, MarkerService $markers): Response
    {
        return new Response($markers->svg($value), 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'private, max-age=86400']);
    }

    /** Every signup as text/csv: what a spreadsheet or a mail merge needs and nothing more. */
    #[Route('/signups.csv', name: 'signups_csv', methods: ['GET'])]
    public function signupsCsv(BetaSignupRepository $signups): Response
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new \RuntimeException('Could not open a temporary stream.');
        }
        fputcsv($handle, ['email', 'name', 'platform', 'availability', 'updates_opt_in', 'status', 'created_at', 'invited_at', 'registered_at'], escape: '\\');
        foreach ($signups->findByStatuses([], 10_000) as $s) {
            fputcsv($handle, [
                $s->getEmail(), $s->getName() ?? '', $s->getPlatform()->value, $s->getAvailability()->value,
                $s->isUpdatesOptIn() ? '1' : '0', $s->getStatus()->value, $s->getCreatedAt()->format(\DateTimeInterface::ATOM),
                $s->getInvitedAt()?->format(\DateTimeInterface::ATOM) ?? '', $s->getRegisteredAt()?->format(\DateTimeInterface::ATOM) ?? '',
            ], escape: '\\');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return new Response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => sprintf('attachment; filename="beta-signups-%s.csv"', (new \DateTimeImmutable())->format('Ymd')),
        ]);
    }

    private function pass(string $code, AccessPassRepository $passes): AccessPass
    {
        $pass = $passes->findByCode($code);
        if (!$pass instanceof AccessPass) {
            throw $this->createNotFoundException('No access pass with that code.');
        }

        return $pass;
    }

    /** "11. 12. 2026, 07:00 – 18:00" in admin wall time; both dates when the window spans days. */
    private function window(AccessPass $pass): string
    {
        $zone = new \DateTimeZone($this->adminTimezone !== '' ? $this->adminTimezone : 'UTC');
        $from = $pass->getValidFrom()->setTimezone($zone);
        $to = $pass->getValidTo()->setTimezone($zone);

        return $from->format('Y-m-d') === $to->format('Y-m-d')
            ? sprintf('%s, %s – %s', $from->format('j. n. Y'), $from->format('H:i'), $to->format('H:i'))
            : sprintf('%s – %s', $from->format('j. n. Y, H:i'), $to->format('j. n. Y, H:i'));
    }

    /**
     * The QR as one SVG path in module units, with the 4-module quiet zone the QR standard asks
     * for. Drawn from the encoder's matrix rather than with SvgWriter, because SvgWriter rounds the
     * margin in pixels. Black on white, ECC H, run-length rows so no hairline seam appears.
     */
    private static function qrSvg(string $payload): string
    {
        $matrix = (new Builder(writer: new SvgWriter(), data: $payload, errorCorrectionLevel: ErrorCorrectionLevel::High, size: 400, margin: 0))->build()->getMatrix();
        $n = $matrix->getBlockCount();
        $path = '';
        for ($row = 0; $row < $n; ++$row) {
            $col = 0;
            while ($col < $n) {
                if ($matrix->getBlockValue($row, $col) !== 1) {
                    ++$col;
                    continue;
                }
                $start = $col;
                while ($col < $n && $matrix->getBlockValue($row, $col) === 1) {
                    ++$col;
                }
                $path .= sprintf('M%d %dh%dv1h-%dz', $start, $row, $col - $start, $col - $start);
            }
        }
        $outer = $n + 8;

        return sprintf(
            '<svg viewBox="-4 -4 %1$d %1$d" shape-rendering="crispEdges" role="img" aria-label="QR %2$s">'
            . '<rect x="-4" y="-4" width="%1$d" height="%1$d" fill="#fff"/><path fill="#000" d="%3$s"/></svg>',
            $outer, htmlspecialchars($payload, ENT_QUOTES), $path,
        );
    }
}
