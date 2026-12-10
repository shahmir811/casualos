<?php

namespace App\Exports;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InvoiceBasedReportExport
{
    public function __construct(
        private $rows,
        private object $totals
    ) {}

    public function download(string $filename): StreamedResponse
    {
        $writer = new Xlsx($this->build());

        return response()->streamDownload(function () use ($writer) {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type'  => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    private function build(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Invoice Based Report');

        $headers = ['Sr#', 'Order #', 'Order Date', 'Volume Name', 'Customer', 'City', 'Total Qty Suits', 'Rate', 'Total Bill'];
        $sheet->fromArray($headers, null, 'A1');
        $sheet->getStyle('A1:I1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FF1D1D1F']],
        ]);

        $r = 2;
        foreach ($this->rows as $i => $row) {
            $sheet->fromArray([
                $i + 1,
                $row->cancelled ? $row->order_number . ' (Cancelled)' : (int) $row->order_number,
                $row->order_date->format('d-m-Y'),
                $row->catalogue_name,
                $row->customer_name,
                $row->city,
                $row->qty,
                $row->rate ?? '',
                $row->bill,
            ], null, "A{$r}");

            if ($row->cancelled) {
                $sheet->getStyle("A{$r}:I{$r}")->getFont()->getColor()->setARGB('FFB91C1C');
            }
            $r++;
        }

        $label = 'TOTAL (' . $this->totals->orders . ' ' . ($this->totals->orders === 1 ? 'order' : 'orders')
            . ($this->totals->cancelled ? ', ' . $this->totals->cancelled . ' cancelled' : '') . ')';

        $sheet->setCellValue("F{$r}", $label);
        $sheet->setCellValue("G{$r}", $this->totals->qty);
        $sheet->setCellValue("I{$r}", $this->totals->bill);
        $sheet->getStyle("A{$r}:I{$r}")->applyFromArray([
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFE8E8ED']],
        ]);

        $sheet->getStyle("I2:I{$r}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("B2:B{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);

        foreach (range('A', 'I') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        return $spreadsheet;
    }
}
