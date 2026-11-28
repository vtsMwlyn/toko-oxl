<?php

namespace App\Http\Controllers;

use App\Models\ActionLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class LogController extends Controller
{
    private const FIELD_LABELS = [
        'date'              => 'tanggal',
        'time'              => 'waktu',
        'status'            => 'status',
        'type'              => 'tipe',
        'customer_name'     => 'pelanggan',
        'queue_number'      => 'antrian',
        'name'              => 'nama',
        'normal_price'      => 'harga normal',
        'customer_price'    => 'harga customer',
        'code'              => 'kode',
        'stock'             => 'stok',
        'low_stock_warning' => 'batas stok rendah',
        'min_qty'           => 'min qty',
        'phone'             => 'telepon',
        'address'           => 'alamat',
        'notes'             => 'catatan',
        'email'             => 'email',
        'role'              => 'role',
        'password'          => 'password',
        'qty'               => 'qty',
        'width_cm'          => 'lebar',
        'height_cm'         => 'tinggi',
        'gap_x_mm'          => 'gap x',
        'gap_y_mm'          => 'gap y',
        'margin_top_mm'     => 'margin atas',
        'margin_right_mm'   => 'margin kanan',
        'margin_bottom_mm'  => 'margin bawah',
        'margin_left_mm'    => 'margin kiri',
    ];

    public function index(Request $request)
    {
        $query = ActionLog::with('user');

        if ($request->date_start) {
            $query->whereDate('created_at', '>=', $request->date_start);
        }

        if ($request->date_end) {
            $query->whereDate('created_at', '<=', $request->date_end);
        }

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $tokens  = preg_split('/\s+/', $search) ?: [];
            $isMysql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);

            foreach ($tokens as $token) {
                $lower = mb_strtolower($token, 'UTF-8');
                $like  = '%' . $lower . '%';

                $matchedRoles = [];
                if (str_contains('admin', $lower)) {
                    $matchedRoles[] = 'Admin';
                }
                if (str_contains('kepala kasir', $lower)) {
                    $matchedRoles[] = 'HeadCashier';
                }
                if (str_contains('kasir', $lower)) {
                    $matchedRoles[] = 'User';
                }

                $matchedFields = [];
                foreach (self::FIELD_LABELS as $fieldKey => $label) {
                    if (str_contains($label, $lower)) {
                        $matchedFields[] = $fieldKey;
                    }
                }

                $query->where(function ($q) use ($like, $isMysql, $matchedRoles, $matchedFields) {
                    $q->whereRaw('LOWER(message) LIKE ?', [$like])
                      ->orWhereRaw('LOWER(CAST(changes AS CHAR)) LIKE ?', [$like])
                      ->orWhereRaw('LOWER(CAST(created_at AS CHAR)) LIKE ?', [$like])
                      ->orWhereHas('user', function ($uq) use ($like, $matchedRoles) {
                          $uq->whereRaw('LOWER(name) LIKE ?', [$like])
                             ->orWhereRaw('LOWER(email) LIKE ?', [$like])
                             ->orWhereRaw('LOWER(role) LIKE ?', [$like]);
                          if (!empty($matchedRoles)) {
                              $uq->orWhereIn('role', $matchedRoles);
                          }
                      });

                    if ($isMysql) {
                        $q->orWhereRaw("LOWER(DATE_FORMAT(created_at, '%e %M %Y %H:%i')) LIKE ?", [$like]);
                    }

                    foreach ($matchedFields as $fieldKey) {
                        $q->orWhereRaw('LOWER(CAST(changes AS CHAR)) LIKE ?', ['%"' . $fieldKey . '"%']);
                    }
                });
            }
        }

        return Inertia::render('Admin/Log/Index', [
            'logs' => $query->orderBy('created_at', 'desc')->paginate(20)->withQueryString(),
            'filters' => [
                'search'     => $search !== '' ? $search : null,
                'date_start' => $request->date_start,
                'date_end'   => $request->date_end,
            ],
        ]);
    }
}
