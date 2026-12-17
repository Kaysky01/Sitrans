<?php

namespace App\Support\Export;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Pembuat file Excel (.xlsx) berdesain untuk semua unduhan laporan Sitrans:
 * kop judul, sub-judul periode, judul bagian, tabel dengan header navy,
 * baris belang, format rupiah, baris total, dan kolom yang sudah dilebarkan.
 *
 * Contoh:
 *   $xlsx = new XlsxReport('Laporan Penjualan', 'Kopi Senja · 1–30 Nov 2026');
 *   $xlsx->sheet('Ringkasan', [34, 22]);
 *   $xlsx->table(['Metrik', 'Nilai'], [['Penjualan', 150000]], ['text', 'money']);
 *   return $xlsx->download('laporan.xlsx');
 */
final class XlsxReport
{
    private const NAVY = '0B2545';

    private const NAVY_SOFT = 'DFEAF6';

    private const ZEBRA = 'F5F8FC';

    private const BORDER = 'D5DEEA';

    private const MUTED = '64748B';

    private const ORANGE = 'D25A42';

    public const MONEY_FORMAT = '"Rp" #,##0;[Red]-"Rp" #,##0';

    private const NUMBER_FORMAT = '#,##0';

    private const DECIMAL_FORMAT = '#,##0.##';

    private const PERCENT_FORMAT = '0.0%';

    private readonly Writer $writer;

    private readonly Options $options;

    private readonly string $path;

    private int $sheetIndex = -1;

    private int $columns = 2;

    public function __construct(
        private readonly string $title,
        private readonly string $subtitle = '',
    ) {
        $this->path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'sitrans-'.bin2hex(random_bytes(12)).'.xlsx';
        $this->options = new Options;
        $this->options->DEFAULT_ROW_HEIGHT = 18;
        $this->writer = new Writer($this->options);
        $this->writer->openToFile($this->path);
    }

    /**
     * Mulai lembar kerja baru dengan kop laporan.
     *
     * @param  array<int, float>  $widths  lebar tiap kolom (karakter)
     */
    public function sheet(string $name, array $widths): self
    {
        $sheet = $this->sheetIndex < 0
            ? $this->writer->getCurrentSheet()
            : $this->writer->addNewSheetAndMakeItCurrent();

        $this->sheetIndex++;
        $this->columns = max(1, count($widths));

        $sheet->setName(mb_substr($name, 0, 31));
        $sheet->setSheetView((new SheetView)->setShowGridLines(false));

        foreach (array_values($widths) as $index => $width) {
            $sheet->setColumnWidth($width, $index + 1);
        }

        $this->mergedRow([$this->title], (new Style)
            ->setFontBold()
            ->setFontSize(16)
            ->setFontColor(self::NAVY)
            ->setCellVerticalAlignment(CellVerticalAlignment::CENTER), 30);

        $this->mergedRow([$this->subtitle !== '' ? $this->subtitle : ' '], (new Style)
            ->setFontSize(10)
            ->setFontColor(self::MUTED));

        $this->mergedRow(['Dibuat '.now()->translatedFormat('d F Y, H:i').' · Sitrans POS'], (new Style)
            ->setFontSize(9)
            ->setFontItalic()
            ->setFontColor(self::MUTED));

        $this->blank();

        return $this;
    }

    /**
     * Judul bagian dengan garis aksen di bawahnya.
     */
    public function section(string $title, ?string $description = null): self
    {
        $this->mergedRow([$title], (new Style)
            ->setFontBold()
            ->setFontSize(12)
            ->setFontColor(self::NAVY)
            ->setBorder(new Border(new BorderPart(Border::BOTTOM, self::ORANGE, Border::WIDTH_MEDIUM))), 22);

        if ($description !== null) {
            $this->mergedRow([$description], (new Style)
                ->setFontSize(9)
                ->setFontColor(self::MUTED)
                ->setShouldWrapText());
        }

        return $this;
    }

    /**
     * Tabel berheader navy dengan baris belang.
     *
     * @param  array<int, string>  $headers
     * @param  iterable<array<int, mixed>>  $rows
     * @param  array<int, string>  $formats  per kolom: text|money|number|decimal|percent|date
     * @param  array<int, mixed>|null  $totals  baris total (null = tanpa)
     */
    public function table(array $headers, iterable $rows, array $formats = [], ?array $totals = null, bool $freezeHeader = false): self
    {
        $headerCells = [];

        foreach ($headers as $index => $header) {
            $headerCells[] = Cell::fromValue($header, $this->headerStyle($formats[$index] ?? 'text'));
        }

        $this->writer->addRow((new Row($headerCells))->setHeight(22));

        if ($freezeHeader) {
            $this->writer->getCurrentSheet()->setSheetView((new SheetView)
                ->setShowGridLines(false)
                ->setFreezeRow($this->writer->getCurrentSheet()->getWrittenRowCount() + 1));
        }

        $count = 0;

        foreach ($rows as $row) {
            $cells = [];

            foreach (array_values($row) as $index => $value) {
                $cells[] = Cell::fromValue($value, $this->bodyStyle($formats[$index] ?? 'text', $count % 2 === 1));
            }

            $this->writer->addRow(new Row($cells));
            $count++;
        }

        if ($count === 0) {
            $this->mergedRow(['Tidak ada data pada periode ini.'], (new Style)
                ->setFontItalic()
                ->setFontSize(10)
                ->setFontColor(self::MUTED)
                ->setCellAlignment(CellAlignment::CENTER)
                ->setBorder($this->thinBorder()), null, count($headers));
        }

        if ($totals !== null) {
            $cells = [];

            foreach (array_values($totals) as $index => $value) {
                $cells[] = Cell::fromValue($value, $this->totalStyle($formats[$index] ?? 'text'));
            }

            $this->writer->addRow((new Row($cells))->setHeight(20));
        }

        return $this->blank();
    }

    /**
     * Daftar label–nilai (mis. ringkasan). Baris dengan penekanan ditulis tebal.
     *
     * @param  array<int, array{0: string, 1: mixed, 2?: string, 3?: bool}>  $pairs  [label, nilai, format, tebal]
     */
    public function keyValues(array $pairs): self
    {
        $zebra = false;

        foreach ($pairs as $pair) {
            [$label, $value] = $pair;
            $format = $pair[2] ?? 'money';
            $strong = $pair[3] ?? false;

            $labelStyle = $strong ? $this->totalStyle('text') : $this->bodyStyle('text', $zebra);
            $valueStyle = $strong ? $this->totalStyle($format) : $this->bodyStyle($format, $zebra);

            $this->writer->addRow(new Row([
                Cell::fromValue($label, $labelStyle),
                Cell::fromValue($value, $valueStyle),
            ]));

            $zebra = ! $zebra;
        }

        return $this->blank();
    }

    public function note(string $text): self
    {
        $this->mergedRow([$text], (new Style)
            ->setFontSize(9)
            ->setFontItalic()
            ->setFontColor(self::MUTED)
            ->setShouldWrapText(), 30);

        return $this;
    }

    public function blank(): self
    {
        $this->writer->addRow(Row::fromValues(['']));

        return $this;
    }

    /**
     * Tutup file dan kirim ke browser, lalu hapus file sementara.
     */
    public function download(string $filename): BinaryFileResponse
    {
        $this->writer->close();

        return response()
            ->download($this->path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend();
    }

    /**
     * Tutup file dan kembalikan path-nya (untuk pengujian).
     */
    public function save(): string
    {
        $this->writer->close();

        return $this->path;
    }

    /**
     * @param  array<int, mixed>  $values
     */
    private function mergedRow(array $values, Style $style, ?float $height = null, ?int $span = null): void
    {
        $row = Row::fromValues($values, $style);

        if ($height !== null) {
            $row->setHeight($height);
        }

        $this->writer->addRow($row);

        $span ??= $this->columns;
        $rowNumber = $this->writer->getCurrentSheet()->getWrittenRowCount();

        if ($span > 1) {
            $this->options->mergeCells(0, $rowNumber, $span - 1, $rowNumber, $this->sheetIndex);
        }
    }

    private function thinBorder(): Border
    {
        return new Border(
            new BorderPart(Border::TOP, self::BORDER, Border::WIDTH_THIN),
            new BorderPart(Border::BOTTOM, self::BORDER, Border::WIDTH_THIN),
            new BorderPart(Border::LEFT, self::BORDER, Border::WIDTH_THIN),
            new BorderPart(Border::RIGHT, self::BORDER, Border::WIDTH_THIN),
        );
    }

    private function headerStyle(string $format): Style
    {
        return (new Style)
            ->setFontBold()
            ->setFontSize(10)
            ->setFontColor('FFFFFF')
            ->setBackgroundColor(self::NAVY)
            ->setCellAlignment($format === 'text' ? CellAlignment::LEFT : CellAlignment::RIGHT)
            ->setCellVerticalAlignment(CellVerticalAlignment::CENTER)
            ->setBorder($this->thinBorder());
    }

    private function bodyStyle(string $format, bool $zebra): Style
    {
        $style = (new Style)
            ->setFontSize(10)
            ->setCellVerticalAlignment(CellVerticalAlignment::CENTER)
            ->setBorder($this->thinBorder());

        if ($zebra) {
            $style->setBackgroundColor(self::ZEBRA);
        }

        return $this->applyFormat($style, $format);
    }

    private function totalStyle(string $format): Style
    {
        $style = (new Style)
            ->setFontBold()
            ->setFontSize(10)
            ->setFontColor(self::NAVY)
            ->setBackgroundColor(self::NAVY_SOFT)
            ->setCellVerticalAlignment(CellVerticalAlignment::CENTER)
            ->setBorder(new Border(
                new BorderPart(Border::TOP, self::NAVY, Border::WIDTH_THIN),
                new BorderPart(Border::BOTTOM, self::NAVY, Border::WIDTH_THIN),
                new BorderPart(Border::LEFT, self::BORDER, Border::WIDTH_THIN),
                new BorderPart(Border::RIGHT, self::BORDER, Border::WIDTH_THIN),
            ));

        return $this->applyFormat($style, $format);
    }

    private function applyFormat(Style $style, string $format): Style
    {
        return match ($format) {
            'money' => $style->setFormat(self::MONEY_FORMAT)->setCellAlignment(CellAlignment::RIGHT),
            'number' => $style->setFormat(self::NUMBER_FORMAT)->setCellAlignment(CellAlignment::RIGHT),
            'decimal' => $style->setFormat(self::DECIMAL_FORMAT)->setCellAlignment(CellAlignment::RIGHT),
            'percent' => $style->setFormat(self::PERCENT_FORMAT)->setCellAlignment(CellAlignment::RIGHT),
            'date' => $style->setFormat('dd mmm yyyy hh:mm')->setCellAlignment(CellAlignment::LEFT),
            default => $style->setCellAlignment(CellAlignment::LEFT),
        };
    }
}
