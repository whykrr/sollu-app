<?php

declare(strict_types=1);

namespace App\Exports\Master;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class AutoSizedArraySheet implements FromArray, ShouldAutoSize, WithStyles, WithTitle
{
    /**
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<int, mixed>  $headings
     */
    public function __construct(
        private array $rows,
        private string $sheetTitle = 'Worksheet',
        private array $headings = [],
        private bool $boldHeader = true,
    ) {}

    public function array(): array
    {
        if (! empty($this->headings)) {
            return array_merge([$this->headings], $this->rows);
        }

        return $this->rows;
    }

    public function title(): string
    {
        return $this->sheetTitle;
    }

    public function styles(Worksheet $sheet): array
    {
        if (! $this->boldHeader || (empty($this->rows) && empty($this->headings))) {
            return [];
        }

        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
