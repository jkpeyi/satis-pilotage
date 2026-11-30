<?php

namespace App\Reports\Rendering;

use App\Reports\Content\ReportContent;
use App\Reports\Content\TableSection;
use App\Reports\Content\TextSection;
use LogicException;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\SimpleType\TblWidth;

/**
 * Fills a deliverable's Word template: control block, text sections and tables.
 * Every value goes through XML escaping; a template variable left unresolved is an error.
 */
final class DocxRenderer
{
    private const BANNER = 'MODÈLE D’EXPORT • V1.0 • Champs entre {{ }} à renseigner automatiquement depuis l’application.';

    private const HEADER_FILL = 'D9E2F3';

    private const MISSING_COLOR = '9C5700';

    private const NOTE_COLOR = '64748B';

    /** Table cells: no space after each line, so that rows stay compact. */
    private const CELL_PARAGRAPH = ['spaceBefore' => 20, 'spaceAfter' => 20];

    private const FIGURE_FILL = 'EEF2F8';

    private const FIGURE_COLOR = '1F3864';

    /** Cell fill and text colour of each tone (table cells coloured by status). */
    private const TONES = [
        'success' => ['DCFCE7', '166534'],
        'warning' => ['FEF3C7', '92400E'],
        'danger' => ['FEE2E2', '991B1B'],
        'neutral' => ['F1F5F9', '475569'],
    ];

    /**
     * @param  array<string, string>  $control  values of the document.* and scope.* variables
     */
    public function render(string $templatePath, ReportContent $content, array $control, string $targetPath, string $templateVersion): void
    {
        Settings::setOutputEscapingEnabled(true);

        $processor = new ReportTemplateProcessor($templatePath);
        $processor->setMacroChars('{{', '}}');

        $processor->replaceLiteral(
            self::BANNER,
            $this->escape(sprintf('EXPORT GÉNÉRÉ PAR SATIS PILOTAGE • MODÈLE V%s • « %s » signale une donnée absente de l’application.', $templateVersion, $this->missing())),
        );

        $provided = [...array_keys($control), ...array_keys($content->sections()), 'document.pending_items'];
        $unresolved = array_diff($processor->remainingVariables(), $provided);
        if ($unresolved !== []) {
            throw new LogicException('Variables non résolues dans '.basename($templatePath).' : '.implode(', ', $unresolved));
        }

        $pendingItems = $content->pendingItems();
        $processor->replaceParagraph('document.pending_items', $pendingItems === []
            ? $this->paragraph('Aucune donnée à confirmer.')
            : $this->paragraph('Données à confirmer avant diffusion :').implode('', array_map(fn (string $item): string => $this->bullet($item), $pendingItems)));

        foreach ($control as $variable => $value) {
            $processor->setValue($variable, $this->clean($value));
        }

        $images = [];
        foreach ($content->sections() as $variable => $section) {
            $xml = $section instanceof TableSection ? $this->table($processor, $section) : $this->text($processor, $section);

            foreach ($content->figures($variable) as $figure) {
                $placeholder = 'report_figure_'.count($images);
                $xml .= $this->paragraph($figure['caption'], italic: true).'<w:p><w:r><w:t>{{'.$placeholder.'}}</w:t></w:r></w:p>';
                $images[$placeholder] = $figure;
            }

            $processor->replaceParagraph($variable, $xml);
        }

        $temporaryFiles = [];
        try {
            foreach ($images as $placeholder => $figure) {
                $file = tempnam(sys_get_temp_dir(), 'figure').'.png';
                file_put_contents($file, $figure['png']);
                $temporaryFiles[] = $file;
                $processor->setImageValue($placeholder, ['path' => $file, 'width' => sprintf('%.1fcm', $figure['width_cm']), 'height' => '']);
            }

            $processor->saveAs($targetPath);
        } finally {
            foreach ($temporaryFiles as $file) {
                @unlink($file);
                @unlink(substr($file, 0, -4));
            }
        }
    }

    private function text(ReportTemplateProcessor $processor, TextSection $section): string
    {
        if ($section->isEmpty()) {
            return $this->paragraph($this->missing(), italic: true);
        }

        return implode('', array_map(
            fn (array $block): string => match ($block['type']) {
                'li' => $this->bullet($block['text'] ?? ''),
                'h2', 'h3' => $this->heading($block['text'] ?? '', $block['type'] === 'h2' ? 'Heading2' : 'Heading3'),
                'note' => $this->note($block['text'] ?? ''),
                'figures' => $this->keyFigures($processor, $block['items'] ?? []),
                'links' => $this->links($block['text'] ?? '', $block['urls'] ?? []),
                // A small empty paragraph after a table keeps the next block from sticking to it.
                'table' => isset($block['table']) ? $this->table($processor, $block['table']).$this->spacer() : '',
                default => $this->paragraph($block['text'] ?? ''),
            },
            $section->blocks(),
        ));
    }

    private function heading(string $text, string $style): string
    {
        return '<w:p><w:pPr><w:pStyle w:val="'.$style.'"/><w:keepNext/></w:pPr><w:r><w:t xml:space="preserve">'.$this->escape($text).'</w:t></w:r></w:p>';
    }

    private function note(string $text): string
    {
        return '<w:p><w:pPr><w:keepNext/><w:spacing w:before="0" w:after="80"/></w:pPr><w:r><w:rPr><w:color w:val="'.self::NOTE_COLOR.'"/><w:sz w:val="17"/></w:rPr><w:t xml:space="preserve">'.$this->escape($text).'</w:t></w:r></w:p>';
    }

    private function spacer(): string
    {
        return '<w:p><w:pPr><w:spacing w:before="0" w:after="120"/></w:pPr></w:p>';
    }

    /**
     * Key figures as tiles: a borderless one-row table, the value large above its label.
     *
     * @param  array<string, string>  $items
     */
    private function keyFigures(ReportTemplateProcessor $processor, array $items): string
    {
        if ($items === []) {
            return '';
        }

        $table = new Table([
            'borderSize' => 36,
            'borderColor' => 'FFFFFF',
            'cellMargin' => 100,
            'unit' => TblWidth::PERCENT,
            'width' => 100 * 50,
        ]);

        $row = $table->addRow(null, ['cantSplit' => true]);
        foreach ($items as $label => $value) {
            $cell = $row->addCell(null, ['bgColor' => self::FIGURE_FILL, 'valign' => 'center']);
            $cell->addText($this->clean($value), ['bold' => true, 'size' => 20, 'color' => self::FIGURE_COLOR], ['alignment' => 'center', 'spaceAfter' => 0]);
            $cell->addText($this->clean($label), ['size' => 8, 'color' => self::NOTE_COLOR], ['alignment' => 'center', 'spaceAfter' => 0]);
        }

        return $processor->tableXml($table).$this->spacer();
    }

    /**
     * @param  list<string>  $urls
     */
    private function links(string $label, array $urls): string
    {
        $runs = '<w:r><w:rPr><w:color w:val="'.self::NOTE_COLOR.'"/><w:sz w:val="17"/></w:rPr><w:t xml:space="preserve">'.$this->escape($label).' </w:t></w:r>';
        if ($urls === []) {
            $runs .= '<w:r><w:rPr><w:i/><w:color w:val="'.self::MISSING_COLOR.'"/><w:sz w:val="17"/></w:rPr><w:t>'.$this->escape($this->missing()).'</w:t></w:r>';
        }

        foreach ($urls as $index => $url) {
            if ($index > 0) {
                $runs .= '<w:r><w:rPr><w:sz w:val="17"/></w:rPr><w:t xml:space="preserve"> · </w:t></w:r>';
            }
            $runs .= $this->hyperlinks('<w:r><w:t>'.$this->linkMarker($url).'</w:t></w:r>', 8.5);
        }

        return '<w:p><w:pPr><w:keepNext/><w:spacing w:before="0" w:after="80"/></w:pPr>'.$runs.'</w:p>';
    }

    private function linkMarker(string $url): string
    {
        return '[[link:'.rtrim(strtr(base64_encode($url), '+/', '-_'), '=').']]';
    }

    /**
     * Turns the link markers into clickable HYPERLINK fields (no relationship needed in the template).
     */
    private function hyperlinks(string $xml, int|float $size): string
    {
        return (string) preg_replace_callback(
            '#<w:r>(?:(?!</w:r>).)*?\[\[link:([A-Za-z0-9_-]+)\]\](?:(?!</w:r>).)*?</w:r>#s',
            function (array $match) use ($size): string {
                $url = (string) base64_decode(strtr($match[1], '-_', '+/'));
                // The link shows the path of the address (e.g. the GitLab project), and opens the full URL.
                $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
                $text = htmlspecialchars($path !== '' ? $path : $url, ENT_XML1 | ENT_QUOTES);
                $escaped = htmlspecialchars($url, ENT_XML1 | ENT_QUOTES);

                return '<w:fldSimple w:instr=" HYPERLINK &quot;'.$escaped.'&quot; "><w:r><w:rPr><w:color w:val="0563C1"/><w:u w:val="single"/><w:sz w:val="'.(int) round($size * 2).'"/></w:rPr><w:t xml:space="preserve">'.$text.'</w:t></w:r></w:fldSimple>';
            },
            $xml,
        );
    }

    private function table(ReportTemplateProcessor $processor, TableSection $section): string
    {
        $rows = $section->rows();
        if ($rows === []) {
            return $this->paragraph('Aucune donnée enregistrée dans l’application pour ce périmètre.', italic: true);
        }

        $max = (int) config('reports.docx_max_rows');
        $columns = $section->documentColumns();
        $size = count($columns) > 8 ? 7 : 8;
        $shown = array_slice($rows, 0, $max);

        $table = new Table([
            'borderSize' => 4,
            'borderColor' => 'A6A6A6',
            'cellMargin' => 50,
            'unit' => TblWidth::PERCENT,
            'width' => 100 * 50,
        ]);

        $header = $table->addRow(null, ['tblHeader' => true, 'cantSplit' => true]);
        foreach ($columns as $column) {
            $header->addCell(null, ['bgColor' => self::HEADER_FILL, 'valign' => 'center'])->addText($column['label'], ['bold' => true, 'size' => $size], self::CELL_PARAGRAPH);
        }

        foreach ($shown as $index => $row) {
            $tableRow = $table->addRow(null, ['cantSplit' => true]);
            foreach ($columns as $column) {
                $value = $row[$column['key']];
                $tone = self::TONES[$section->tone($index, $column['key']) ?? ''] ?? null;
                $cell = $tableRow->addCell(null, ['valign' => 'center'] + ($tone !== null ? ['bgColor' => $tone[0]] : []));
                if ($value !== null) {
                    foreach (explode("\n", $value) as $line) {
                        // A link column: a marker replaced by a HYPERLINK field once the table XML is written.
                        $cell->addText(($column['link'] ?? false) ? $this->linkMarker($line) : $this->clean($line), ['size' => $size] + ($tone !== null ? ['color' => $tone[1], 'bold' => true] : []), self::CELL_PARAGRAPH);
                    }
                } elseif ($column['required']) {
                    $cell->addText($this->missing(), ['size' => $size, 'italic' => true, 'color' => self::MISSING_COLOR], self::CELL_PARAGRAPH);
                } else {
                    $cell->addText('—', ['size' => $size], self::CELL_PARAGRAPH);
                }
            }
        }

        $xml = $this->hyperlinks($processor->tableXml($table), $size);

        if (count($rows) > count($shown)) {
            $xml .= $this->paragraph(sprintf('Extrait : %d premières lignes sur %d. La liste complète figure dans l’annexe XLSX.', count($shown), count($rows)), italic: true);
        }

        return $xml;
    }

    private function paragraph(string $text, bool $italic = false): string
    {
        $runProperties = $italic ? '<w:rPr><w:i/></w:rPr>' : '';

        return '<w:p><w:r>'.$runProperties.'<w:t xml:space="preserve">'.$this->escape($text).'</w:t></w:r></w:p>';
    }

    private function bullet(string $text): string
    {
        return '<w:p><w:pPr><w:pStyle w:val="ListBullet"/></w:pPr><w:r><w:t xml:space="preserve">'.$this->escape($text).'</w:t></w:r></w:p>';
    }

    private function escape(string $text): string
    {
        // Control characters are invalid in XML 1.0 and would corrupt the document.
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text);

        return htmlspecialchars($this->clean($text), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * Removes control characters (invalid in XML 1.0, they would corrupt the document) and splits
     * any "{{" typed by a user with a zero-width space so it is never taken for a template variable.
     */
    private function clean(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text);

        return str_replace('{{', "{\u{200B}{", $text);
    }

    private function missing(): string
    {
        return (string) config('reports.missing_value');
    }
}
