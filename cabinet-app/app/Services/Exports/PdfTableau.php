<?php

namespace App\Services\Exports;

/**
 * Générateur PDF minimal pour les états en tableau de grande taille (grand livre de milliers de lignes), là où dompdf
 * devient trop lent : texte Helvetica (encodage WinAnsi), filets et fonds, pages A4, numérotation « Page n / N ».
 * Coordonnées en points, origine en haut à gauche (converties pour le PDF).
 */
class PdfTableau
{
    public const L = 595.28;
    public const H = 841.89;

    private array $pages = [];
    private string $flux = '';

    /** Largeurs Helvetica (1/1000 em) des caractères 32 à 126 ; 556 pour les autres. */
    private const LARGEURS = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556,
        278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944,
        667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556,
        500, 722, 500, 500, 500, 334, 260, 334, 584];

    private const POLICES = ['n' => 'F1', 'g' => 'F2', 'i' => 'F3'];

    public function nouvellePage(): void
    {
        if ($this->flux !== '' || $this->pages) $this->pages[] = $this->flux;
        $this->flux = '';
    }

    public function nbPages(): int
    {
        return count($this->pages) + 1;
    }

    private static function code(string $s): string
    {
        $s = strtr($s, ['’' => "'", '‘' => "'", '…' => '...', ' ' => ' ', ' ' => ' ']);
        return (string) @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
    }

    /** Largeur d'un texte en points. */
    public static function largeur(string $s, float $taille, string $style = 'n'): float
    {
        $w = 0;
        foreach (str_split(self::code($s)) as $c) {
            $o = ord($c);
            $w += $o >= 32 && $o <= 126 ? self::LARGEURS[$o - 32] : 556;
        }
        return $w * $taille / 1000 * ($style === 'g' ? 1.06 : 1);
    }

    /** Texte raccourci (« … ») pour tenir dans la largeur. */
    public static function couper(string $s, float $max, float $taille, string $style = 'n'): string
    {
        if (self::largeur($s, $taille, $style) <= $max) return $s;
        while ($s !== '' && self::largeur($s.'...', $taille, $style) > $max) $s = mb_substr($s, 0, -1);
        return rtrim($s).'...';
    }

    /** Texte à (x, y) : y = ligne de base depuis le haut ; $aligne 'g', 'd' (x = bord droit) ou 'c' (x = centre). */
    public function texte(float $x, float $y, string $s, float $taille = 8, string $style = 'n', string $aligne = 'g', ?array $rvb = null): void
    {
        if ($s === '') return;
        if ($aligne !== 'g') {
            $w = self::largeur($s, $taille, $style);
            $x -= $aligne === 'd' ? $w : $w / 2;
        }
        $t = str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], self::code($s));
        $couleur = $rvb ? sprintf('%.3F %.3F %.3F rg ', ...$rvb) : '0 g ';
        $this->flux .= sprintf("BT %s/%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n", $couleur, self::POLICES[$style], $taille, $x, self::H - $y, $t);
    }

    public function trait(float $x1, float $y1, float $x2, float $y2, float $epaisseur = 0.5, float $gris = 0.6): void
    {
        $this->flux .= sprintf("%.3F G %.2F w %.2F %.2F m %.2F %.2F l S\n", $gris, $epaisseur, $x1, self::H - $y1, $x2, self::H - $y2);
    }

    /** Rectangle plein : (x, y) coin haut gauche. */
    public function fond(float $x, float $y, float $l, float $h, array $rvb): void
    {
        $this->flux .= sprintf("%.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f\n", ...[...$rvb, $x, self::H - $y - $h, $l, $h]);
    }

    /** Document PDF ; « {NB} » dans un texte est remplacé par le nombre de pages. */
    public function sortie(): string
    {
        $pages = [...$this->pages, $this->flux];
        $n = count($pages);
        $obj = [];                                                             // numéro => contenu
        $obj[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $polices = ['F1' => 'Helvetica', 'F2' => 'Helvetica-Bold', 'F3' => 'Helvetica-Oblique'];
        $i = 3; $ref = [];
        foreach ($polices as $k => $nom) { $obj[$i] = '<< /Type /Font /Subtype /Type1 /BaseFont /'.$nom.' /Encoding /WinAnsiEncoding >>'; $ref[] = '/'.$k.' '.$i.' 0 R'; $i++; }
        $ressources = '<< /Font << '.implode(' ', $ref).' >> >>';
        $kids = [];
        foreach ($pages as $p) {
            $contenu = str_replace('{NB}', (string) $n, $p);
            $obj[$i] = '<< /Length '.strlen($contenu)." >>\nstream\n".$contenu."\nendstream";
            $obj[$i + 1] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources %s /Contents %d 0 R >>', self::L, self::H, $ressources, $i);
            $kids[] = ($i + 1).' 0 R';
            $i += 2;
        }
        $obj[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$n.' >>';
        ksort($obj);
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n"; $pos = [];
        foreach ($obj as $k => $v) { $pos[$k] = strlen($out); $out .= $k." 0 obj\n".$v."\nendobj\n"; }
        $xref = strlen($out);
        $out .= "xref\n0 ".(count($obj) + 1)."\n0000000000 65535 f \n";
        foreach ($pos as $p) $out .= sprintf("%010d 00000 n \n", $p);
        return $out."trailer\n<< /Size ".(count($obj) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";
    }
}
