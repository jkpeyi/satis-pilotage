<?php

namespace App\Reports\Content;

/**
 * Blocks replacing one {{variable}} of a template: paragraphs and bullet items, and for the
 * laid-out deliverables (L3) headings, short notes, key figures, links and tables.
 *
 * @phpstan-type Block array{type: 'p'|'li'|'h2'|'h3'|'note'|'figures'|'links'|'table', text?: string, items?: array<string, string>, urls?: list<string>, table?: TableSection}
 */
final class TextSection
{
    /** @var list<Block> */
    private array $blocks = [];

    public function paragraph(string $text): self
    {
        $this->blocks[] = ['type' => 'p', 'text' => $text];

        return $this;
    }

    /**
     * @param  iterable<string>  $items
     */
    public function bullets(iterable $items): self
    {
        foreach ($items as $item) {
            $this->blocks[] = ['type' => 'li', 'text' => $item];
        }

        return $this;
    }

    /**
     * A heading inside the section: 2 under the template's section title, 3 below.
     */
    public function heading(string $text, int $level = 2): self
    {
        $this->blocks[] = ['type' => $level <= 2 ? 'h2' : 'h3', 'text' => $text];

        return $this;
    }

    /**
     * A short line in small grey type, e.g. the identifiers under an application's name.
     */
    public function note(string $text): self
    {
        $this->blocks[] = ['type' => 'note', 'text' => $text];

        return $this;
    }

    /**
     * Key figures shown side by side as tiles: label => value.
     *
     * @param  array<string, string|int>  $items
     */
    public function figures(array $items): self
    {
        $this->blocks[] = ['type' => 'figures', 'items' => array_map(fn (string|int $value): string => (string) $value, $items)];

        return $this;
    }

    /**
     * A label followed by clickable addresses.
     *
     * @param  list<string>  $urls
     */
    public function links(string $label, array $urls): self
    {
        $this->blocks[] = ['type' => 'links', 'text' => $label, 'urls' => $urls];

        return $this;
    }

    /**
     * A table inside the text, e.g. the components of one application. It is not written in the
     * XLSX annex: give the full list with ReportContent::annex().
     */
    public function table(TableSection $table): self
    {
        $this->blocks[] = ['type' => 'table', 'table' => $table];

        return $this;
    }

    public function isEmpty(): bool
    {
        return $this->blocks === [];
    }

    /**
     * @return list<Block>
     */
    public function blocks(): array
    {
        return $this->blocks;
    }

    /**
     * Blocks as plain data, for the snapshot.
     *
     * @return list<array<string, mixed>>
     */
    public function toSnapshot(): array
    {
        return array_map(
            fn (array $block): array => isset($block['table']) ? ['type' => 'table', ...$block['table']->toSnapshot()] : $block,
            $this->blocks,
        );
    }
}
