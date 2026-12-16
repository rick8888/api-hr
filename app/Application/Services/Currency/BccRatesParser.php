<?php

declare(strict_types=1);

namespace App\Application\Services\Currency;

use Carbon\Carbon;
use DOMDocument;
use DOMXPath;

/**
 * Lecture de la page « Cours de change » de la Banque Centrale du Congo (1.7).
 *
 * La BCC ne publie ni API ni flux : la page contient un tableau
 * « Code | Devise | Moyen | Achat | Vente | … » (montants en CDF pour une
 * unité de devise, format « 2 256,5400 ») et la date du marché officiel
 * (« 16/12/2026 »). Rien n'est deviné : sans date ou sans cours lisible,
 * la lecture échoue.
 */
final class BccRatesParser
{
    /**
     * @return array{date: string, rates: array<string, array{mid: float, buy: ?float, sell: ?float}>}
     *
     * @throws BccRatesException
     */
    public function parse(string $html): array
    {
        if (trim($html) === '') {
            throw new BccRatesException('Page BCC vide.');
        }

        return [
            'date' => $this->publicationDate($html),
            'rates' => $this->rates($html),
        ];
    }

    /** Date du marché officiel, au format Y-m-d. */
    private function publicationDate(string $html): string
    {
        $text = $this->text($html);

        $anchor = mb_stripos($text, 'Marché officiel des changes');
        $candidates = [];
        if ($anchor !== false) {
            // Dernière mention : le bandeau du tableau (la première est le titre de page).
            $offset = 0;
            while (($pos = mb_stripos($text, 'Marché officiel des changes', $offset)) !== false) {
                if (preg_match('~(\d{2})/(\d{2})/(\d{4})~u', mb_substr($text, $pos, 120), $m)) {
                    $candidates[] = $m;
                }
                $offset = $pos + 1;
            }
        }

        if ($candidates === []) {
            throw new BccRatesException('Date de publication introuvable sur la page BCC.');
        }

        [, $day, $month, $year] = $candidates[array_key_last($candidates)];
        if (! checkdate((int) $month, (int) $day, (int) $year)) {
            throw new BccRatesException('Date de publication BCC invalide.');
        }

        return Carbon::createFromDate((int) $year, (int) $month, (int) $day)->toDateString();
    }

    /** @return array<string, array{mid: float, buy: ?float, sell: ?float}> */
    private function rates(string $html): array
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $rates = [];
        foreach ((new DOMXPath($dom))->query('//tr') ?: [] as $row) {
            $cells = [];
            foreach ($row->childNodes as $cell) {
                if (in_array(strtolower($cell->nodeName), ['td', 'th'], true)) {
                    $cells[] = trim(preg_replace('/\s+/u', ' ', $cell->textContent) ?? '');
                }
            }
            if (count($cells) < 3 || ! preg_match('/^[A-Z]{3}$/', $cells[0])) {
                continue;
            }

            // Colonnes numériques après le code et le libellé : moyen, achat, vente.
            $numbers = [];
            foreach (array_slice($cells, 1) as $value) {
                $number = $this->number($value);
                if ($number !== null) {
                    $numbers[] = $number;
                }
                if (count($numbers) === 3) {
                    break;
                }
            }
            if ($numbers === [] || $numbers[0] <= 0) {
                continue;
            }

            $rates[$cells[0]] ??= [
                'mid' => $numbers[0],
                'buy' => $numbers[1] ?? null,
                'sell' => $numbers[2] ?? null,
            ];
        }

        if ($rates === []) {
            throw new BccRatesException('Tableau des cours introuvable sur la page BCC.');
        }

        return $rates;
    }

    /** « 2 256,5400 » → 2256.54 ; null si ce n'est pas un montant (libellé, pourcentage). */
    private function number(string $value): ?float
    {
        $value = str_replace(["\u{00A0}", "\u{202F}", ' '], '', $value);
        if (! preg_match('/^\d+(,\d+)?$/', $value)) {
            return null;
        }

        return (float) str_replace(',', '.', $value);
    }

    private function text(string $html): string
    {
        $html = preg_replace('~<(script|style)\b[^>]*>.*?</\1>~is', ' ', $html) ?? $html;
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_replace('/\s+/u', ' ', $text) ?? $text;
    }
}
