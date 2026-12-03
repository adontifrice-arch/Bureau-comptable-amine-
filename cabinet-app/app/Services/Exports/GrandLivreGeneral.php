<?php

namespace App\Services\Exports;

use App\Models\Client;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\SimpleType\Jc;

/**
 * Grand livre général (tous les comptes ou une plage) en PDF, Excel et Word : pour chaque compte, à-nouveaux et mouvements
 * de l'exercice avec le solde progressif, total et solde du compte ; total général.
 * $G : GrandLivre::generalParCompte().
 */
class GrandLivreGeneral
{
    public const ENTETES = ['Date', 'Jnl', 'Libellé', 'Lettre', 'Débit', 'Crédit', 'Solde'];

    public static function nom(Client $c, int $annee, string $ext): string
    {
        return 'Grand livre '.$annee.' - '.Str::of($c->nom)->ascii()->replaceMatches('/[^A-Za-z0-9 _-]/', '')->trim().'.'.$ext;
    }

    /** Fichier temporaire (à supprimer après envoi). */
    public static function fichier(Client $c, int $annee, array $G, string $plage, string $format): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'gl');
        @set_time_limit(300);
        match ($format) {
            'xlsx' => (new Xlsx(self::classeur($c, $annee, $G, $plage)))->save($tmp),
            'docx' => \PhpOffice\PhpWord\IOFactory::createWriter(self::document($c, $annee, $G, $plage), 'Word2007')->save($tmp),
            default => file_put_contents($tmp, self::pdf($c, $annee, $G, $plage)),
        };
        return $tmp;
    }

    // ---------- PDF ----------

    /** PDF A4 (générateur PdfTableau : rapide même pour des milliers de lignes), en-tête de colonnes répété sur chaque page. */
    public static function pdf(Client $c, int $annee, array $G, string $plage): string
    {
        $P = new PdfTableau();
        $g = 28; $d = PdfTableau::L - 28; $h = 10.5; $bas = PdfTableau::H - 40; $t = 7.3;
        // Colonnes : [x, alignement, largeur]
        $col = ['date' => [$g, 'g'], 'jnl' => [$g + 50, 'g'], 'lib' => [$g + 76, 'g', 222], 'let' => [$g + 302, 'g'], 'deb' => [$d - 146, 'd'], 'cre' => [$d - 76, 'd'], 'sol' => [$d, 'd']];
        $n = fn ($v) => (float) $v ? number_format((float) $v, 3, ',', ' ') : '';
        $s3 = fn ($v) => number_format((float) $v, 3, ',', ' ');
        $titre = 'Grand livre général '.$annee.' — '.$c->nom;
        $y = 0;
        $entete = function (bool $premiere) use ($P, $c, $annee, $plage, $titre, $g, $d, $col, &$y) {
            $P->nouvellePage();
            if ($premiere) {
                $P->texte(PdfTableau::L / 2, 46, 'GRAND LIVRE GÉNÉRAL '.$annee, 14, 'g', 'c');
                $P->texte(PdfTableau::L / 2, 62, $c->nom.($c->matricule_fiscal ? ' · MF '.$c->matricule_fiscal : ''), 9.5, 'g', 'c');
                $P->texte(PdfTableau::L / 2, 75, 'Du 01/01/'.$annee.' au 31/12/'.$annee.' — '.$plage, 8, 'i', 'c', [0.3, 0.3, 0.3]);
                $y = 90;
            } else {
                $P->texte($g, 30, PdfTableau::couper($titre, 400, 7.5, 'i'), 7.5, 'i', 'g', [0.4, 0.4, 0.4]);
                $y = 40;
            }
            $P->fond($g, $y, $d - $g, 13, [0.886, 0.91, 0.941]);
            foreach (['date' => 'Date', 'jnl' => 'Jnl', 'lib' => 'Libellé', 'let' => 'Lettre', 'deb' => 'Débit', 'cre' => 'Crédit', 'sol' => 'Solde'] as $k => $l) {
                $P->texte($col[$k][0] + ($col[$k][1] === 'g' ? 2 : -2), $y + 9.3, $l, 7.5, 'g', $col[$k][1]);
            }
            $P->texte($d, PdfTableau::H - 22, 'Page '.$P->nbPages().' / {NB}', 7, 'n', 'd', [0.4, 0.45, 0.55]);
            $y += 13;
        };
        $place = function (float $besoin) use (&$y, $bas, $entete) { if ($y + $besoin > $bas) $entete(false); };
        $ligne = function (array $v, string $style = 'n', ?array $rvb = null) use ($P, $col, $t, $h, &$y) {
            foreach ($v as $k => $txt) {
                [$x, $al] = $col[$k];
                $txt = isset($col[$k][2]) ? PdfTableau::couper((string) $txt, $col[$k][2], $t, $style) : (string) $txt;
                $P->texte($x + ($al === 'g' ? 2 : -2), $y + 7.8, $txt, $t, $style, $al, $rvb);
            }
            $y += $h;
        };
        $entete(true);
        foreach ($G['comptes'] as $x) {
            $place($h * 3);
            $P->fond($g, $y + 1, $d - $g, $h, [0.945, 0.961, 0.976]);
            $P->texte($g + 2, $y + 8.6, PdfTableau::couper($x['compte'].'   '.$x['libelle'], $d - $g - 4, 8, 'g'), 8, 'g');
            $y += $h + 1;
            foreach ($x['lignes'] as $l) {
                if ($y + $h > $bas) {
                    $entete(false);
                    $P->texte($g + 2, $y + 8, $x['compte'].'   '.$x['libelle'].' (suite)', 7.5, 'i', 'g', [0.4, 0.4, 0.4]);
                    $y += $h;
                }
                $ligne(['date' => dfr($l['date']), 'jnl' => $l['journal'], 'lib' => $l['libelle'], 'let' => (string) $l['lettre'],
                    'deb' => $n($l['debit']), 'cre' => $n($l['credit']), 'sol' => $s3($l['solde'])], $l['an'] ? 'i' : 'n', $l['an'] ? [0.57, 0.25, 0.05] : null);
            }
            $place($h + 4);
            $P->trait($g, $y + 1, $d, $y + 1, 0.6, 0.55);
            $ligne(['let' => '', 'lib' => '', 'deb' => $s3($x['debit']), 'cre' => $s3($x['credit']), 'sol' => $s3($x['solde'])], 'g');
            $P->texte($col['let'][0] + 24, $y - $h + 7.8, 'Total '.$x['compte'], $t, 'g', 'd');
            $y += 5;
        }
        if ($G['comptes']) {
            $place($h + 8);
            $P->fond($g, $y, $d - $g, $h + 3, [0.886, 0.91, 0.941]);
            $y += 1.5;
            $ligne(['deb' => $s3($G['T']['debit']), 'cre' => $s3($G['T']['credit']), 'sol' => $s3($G['T']['solde'])], 'g');
            $P->texte($col['let'][0] + 24, $y - $h + 7.8, 'TOTAL GÉNÉRAL ('.count($G['comptes']).' compte'.(count($G['comptes']) > 1 ? 's' : '').')', $t, 'g', 'd');
        } else {
            $P->texte(PdfTableau::L / 2, $y + 20, 'Aucun mouvement sur '.$annee.'.', 9, 'i', 'c', [0.4, 0.4, 0.4]);
        }
        return $P->sortie();
    }

    // ---------- Excel ----------

    public static function classeur(Client $c, int $annee, array $G, string $plage): Spreadsheet
    {
        $ss = new Spreadsheet();
        $ss->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $ws = $ss->getActiveSheet()->setTitle('Grand livre '.$annee);
        foreach (['A' => 11, 'B' => 6, 'C' => 52, 'D' => 7, 'E' => 15, 'F' => 15, 'G' => 16] as $col => $w) $ws->getColumnDimension($col)->setWidth($w);

        $ws->setCellValue('A1', 'GRAND LIVRE GÉNÉRAL '.$annee);
        $ws->getStyle('A1')->getFont()->setSize(14)->setBold(true);
        $ws->setCellValueExplicit('A2', (string) ($c->nom.($c->matricule_fiscal ? ' · MF '.$c->matricule_fiscal : '').' — du 01/01/'.$annee.' au 31/12/'.$annee.' — '.$plage), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $ws->getStyle('A2')->getFont()->setItalic(true);

        $r = 4;
        $ws->fromArray(self::ENTETES, null, 'A'.$r);
        $ws->getStyle("A$r:G$r")->getFont()->setBold(true);
        $ws->getStyle("A$r:G$r")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E2E8F0');
        $ws->getStyle("A$r:G$r")->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN);
        $ws->freezePane('A5');
        $premiere = $r + 1;
        foreach ($G['comptes'] as $x) {
            $r++;
            $ws->setCellValueExplicit("A$r", $x['compte'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $ws->setCellValueExplicit("C$r", (string) $x['libelle'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);      // texte : jamais une formule
            $ws->getStyle("A$r:G$r")->getFont()->setBold(true);
            $ws->getStyle("A$r:G$r")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F1F5F9');
            foreach ($x['lignes'] as $l) {
                $r++;
                $ws->setCellValue("A$r", \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($l['date']));
                $ws->setCellValueExplicit("B$r", (string) $l['journal'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $ws->setCellValueExplicit("C$r", (string) $l['libelle'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $ws->setCellValueExplicit("D$r", (string) $l['lettre'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $ws->setCellValue("E$r", $l['debit'] ?: null);
                $ws->setCellValue("F$r", $l['credit'] ?: null);
                $ws->setCellValue("G$r", $l['solde']);
                if ($l['an']) $ws->getStyle("A$r:G$r")->getFont()->setItalic(true);
            }
            $r++;
            $ws->setCellValue("C$r", 'Total '.$x['compte']);
            $ws->setCellValue("E$r", $x['debit']); $ws->setCellValue("F$r", $x['credit']); $ws->setCellValue("G$r", $x['solde']);
            $ws->getStyle("A$r:G$r")->getFont()->setBold(true);
            $ws->getStyle("C$r")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $ws->getStyle("A$r:G$r")->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);
        }
        $r += 2;
        $ws->setCellValue("C$r", 'TOTAL GÉNÉRAL ('.count($G['comptes']).' compte'.(count($G['comptes']) > 1 ? 's' : '').')');
        $ws->setCellValue("E$r", $G['T']['debit']); $ws->setCellValue("F$r", $G['T']['credit']); $ws->setCellValue("G$r", $G['T']['solde']);
        $ws->getStyle("A$r:G$r")->getFont()->setBold(true);
        $ws->getStyle("C$r")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $ws->getStyle("A$r:G$r")->getBorders()->getTop()->setBorderStyle(Border::BORDER_DOUBLE);

        $ws->getStyle("A$premiere:A$r")->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $ws->getStyle("A$premiere:A$r")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        $ws->getStyle("E$premiere:G$r")->getNumberFormat()->setFormatCode('#,##0.000;-#,##0.000;""');
        $ws->getPageSetup()->setOrientation(PageSetup::ORIENTATION_PORTRAIT)->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0);
        $ws->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(4, 4);
        return $ss;
    }

    // ---------- Word ----------

    public static function document(Client $c, int $annee, array $G, string $plage): PhpWord
    {
        \PhpOffice\PhpWord\Settings::setOutputEscapingEnabled(true);      // libellés avec & ou < échappés par PhpWord
        $w = new PhpWord();
        $w->setDefaultFontName('Calibri');
        $w->setDefaultFontSize(8);
        $s = $w->addSection(['orientation' => 'portrait', 'marginLeft' => 600, 'marginRight' => 600, 'marginTop' => 700, 'marginBottom' => 700]);
        $s->addText('GRAND LIVRE GÉNÉRAL '.$annee, ['bold' => true, 'size' => 14], ['alignment' => Jc::CENTER, 'spaceAfter' => 60]);
        $s->addText($c->nom.($c->matricule_fiscal ? ' · MF '.$c->matricule_fiscal : ''), ['bold' => true, 'size' => 10], ['alignment' => Jc::CENTER, 'spaceAfter' => 0]);
        $s->addText('Du 01/01/'.$annee.' au 31/12/'.$annee.' — '.$plage, ['italic' => true, 'size' => 9], ['alignment' => Jc::CENTER, 'spaceAfter' => 200]);
        $s->addFooter()->addPreserveText('Page {PAGE} / {NUMPAGES}', ['size' => 7, 'color' => '64748B'], ['alignment' => Jc::RIGHT]);

        $largeurs = [1000, 500, 4300, 550, 1300, 1300, 1400];        // ≈ 10 350 twips (A4 portrait, marges 1 cm)
        $t = $s->addTable(['borderSize' => 4, 'borderColor' => 'CBD5E1', 'cellMargin' => 40]);
        $p0 = ['spaceAfter' => 0]; $pd = ['spaceAfter' => 0, 'alignment' => Jc::END];
        $t->addRow(null, ['tblHeader' => true]);
        foreach (self::ENTETES as $i => $h) $t->addCell($largeurs[$i], ['bgColor' => 'E2E8F0'])->addText($h, ['bold' => true], $i >= 4 ? $pd : $p0);
        $n = fn ($v) => $v ? number_format((float) $v, 3, ',', ' ') : '';
        foreach ($G['comptes'] as $x) {
            $t->addRow();
            $t->addCell(array_sum($largeurs), ['gridSpan' => 7, 'bgColor' => 'F1F5F9'])->addText($x['compte'].'  '.$x['libelle'], ['bold' => true], $p0);
            foreach ($x['lignes'] as $l) {
                $f = $l['an'] ? ['italic' => true] : [];
                $t->addRow();
                $t->addCell($largeurs[0])->addText(date('d/m/Y', strtotime($l['date'])), $f, $p0);
                $t->addCell($largeurs[1])->addText((string) $l['journal'], $f, $p0);
                $t->addCell($largeurs[2])->addText($l['libelle'], $f, $p0);
                $t->addCell($largeurs[3])->addText((string) $l['lettre'], $f, $p0);
                $t->addCell($largeurs[4])->addText($n($l['debit']), $f, $pd);
                $t->addCell($largeurs[5])->addText($n($l['credit']), $f, $pd);
                $t->addCell($largeurs[6])->addText(number_format($l['solde'], 3, ',', ' '), $f, $pd);
            }
            $t->addRow();
            $t->addCell($largeurs[0] + $largeurs[1] + $largeurs[2] + $largeurs[3], ['gridSpan' => 4])->addText('Total '.$x['compte'], ['bold' => true], $pd);
            foreach (['debit' => 4, 'credit' => 5, 'solde' => 6] as $k => $i) $t->addCell($largeurs[$i])->addText(number_format($x[$k], 3, ',', ' '), ['bold' => true], $pd);
        }
        $t->addRow();
        $t->addCell($largeurs[0] + $largeurs[1] + $largeurs[2] + $largeurs[3], ['gridSpan' => 4, 'bgColor' => 'E2E8F0'])
            ->addText('TOTAL GÉNÉRAL ('.count($G['comptes']).' compte'.(count($G['comptes']) > 1 ? 's' : '').')', ['bold' => true], $pd);
        foreach (['debit' => 4, 'credit' => 5, 'solde' => 6] as $k => $i) $t->addCell($largeurs[$i], ['bgColor' => 'E2E8F0'])->addText(number_format($G['T'][$k], 3, ',', ' '), ['bold' => true], $pd);
        return $w;
    }
}
