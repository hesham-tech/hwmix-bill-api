<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ActivityLogsExport implements FromQuery, WithHeadings, WithMapping, WithStyles
{
    protected $query;

    public function __construct($query)
    {
        $this->query = $query;
    }

    public function query()
    {
        return clone $this->query;
    }

    public function headings(): array
    {
        return [
            'الرقم',
            'المستخدم',
            'الإجراء',
            'الوصف',
            'النوع',
            'التاريخ',
            'IP Address',
        ];
    }

    public function map($activity): array
    {
        $data = (new \App\Http\Resources\ActivityLogResource($activity))->resolve(request());
        return [$data['id'], $data['user']['name'] ?? 'النظام', $data['action'], $data['description'],
            $data['model'] ? class_basename($data['model']) : '-', $data['created_at'], $data['ip_address'] ?? '-'];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
