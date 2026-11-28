<?php

namespace App\Http\Controllers;

use App\Models\ActionLog;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;

class LogController extends Controller
{
    private const FIELD_LABELS = [
        // Sale
        'date'              => 'Tanggal',
        'time'              => 'Waktu',
        'status'            => 'Status',
        'type'              => 'Tipe',
        'customer_name'     => 'Pelanggan',
        'queue_number'      => 'Antrian',
        // Product / Variant / Discount
        'name'              => 'Nama',
        'normal_price'      => 'Harga Normal',
        'customer_price'    => 'Harga Customer',
        'code'              => 'Kode',
        'stock'             => 'Stok',
        'low_stock_warning' => 'Batas Stok Rendah',
        'min_qty'           => 'Min Qty',
        // Customer
        'phone'             => 'Telepon',
        'address'           => 'Alamat',
        'notes'             => 'Catatan',
        // User
        'email'             => 'Email',
        'role'              => 'Role',
        'password'          => 'Password',
        // Barcode config
        'qty'               => 'Qty',
        'width_cm'          => 'Lebar (cm)',
        'height_cm'         => 'Tinggi (cm)',
        'gap_x_mm'          => 'Gap X (mm)',
        'gap_y_mm'          => 'Gap Y (mm)',
        'margin_top_mm'     => 'Margin Atas (mm)',
        'margin_right_mm'   => 'Margin Kanan (mm)',
        'margin_bottom_mm'  => 'Margin Bawah (mm)',
        'margin_left_mm'    => 'Margin Kiri (mm)',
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

        $query->orderBy('created_at', 'desc')->orderBy('id', 'desc');

        $search = trim((string) $request->input('search', ''));

        if ($search === '') {
            $logs = $query->paginate(20)->withQueryString();
        } else {
            $tokens = array_map(
                fn ($t) => mb_strtolower($t, 'UTF-8'),
                preg_split('/\s+/', $search) ?: []
            );

            $perPage      = 20;
            $page         = max(1, (int) $request->input('page', 1));
            $offset       = ($page - 1) * $perPage;
            $matchedCount = 0;
            $pageItems    = [];

            foreach ($query->lazy(1000) as $log) {
                if ($this->matchesSearch($log, $tokens)) {
                    if ($matchedCount >= $offset && count($pageItems) < $perPage) {
                        $pageItems[] = $log;
                    }
                    $matchedCount++;
                }
            }

            $logs = (new LengthAwarePaginator(
                $pageItems,
                $matchedCount,
                $perPage,
                $page,
                ['path' => $request->url()]
            ))->withQueryString();
        }

        return Inertia::render('Admin/Log/Index', [
            'logs' => $logs,
            'filters' => [
                'search'     => $search !== '' ? $search : null,
                'date_start' => $request->date_start,
                'date_end'   => $request->date_end,
            ],
        ]);
    }

    private function matchesSearch(ActionLog $log, array $tokens): bool
    {
        $haystack = mb_strtolower($this->buildSearchableText($log), 'UTF-8');

        foreach ($tokens as $token) {
            if (!str_contains($haystack, $token)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Build a searchable string mirroring everything displayed on a LogCard in the frontend,
     * plus raw timestamp/field values so both UI text and raw values match.
     */
    private function buildSearchableText(ActionLog $log): string
    {
        $parts = [];

        // User header (name, role badge label, raw role, email)
        if ($log->user) {
            $role = $log->user->role;
            $roleLabel = match ($role) {
                'Admin'       => 'Admin',
                'HeadCashier' => 'Kepala Kasir',
                default       => 'Kasir',
            };
            $parts[] = $log->user->name;
            $parts[] = $roleLabel;
            $parts[] = $role;
            if ($log->user->email) {
                $parts[] = $log->user->email;
            }
        }

        // Timestamp (frontend display format "29 November 2026 · 00:30" + raw "2026-11-29 00:30:00")
        if ($log->created_at) {
            $parts[] = $log->created_at->format('j F Y · H:i');
            $parts[] = $log->created_at->format('Y-m-d H:i:s');
        }

        // Message
        if ($log->message) {
            $parts[] = $log->message;
        }

        // ChangesPills sections & pills (exact mirror of resources/js/Pages/Admin/Log/Index.jsx)
        $changes = is_array($log->changes) ? $log->changes : [];
        if (!empty($changes)) {
            $grouped = [
                'created'     => [],
                'deleted'     => [],
                'updated'     => [],
                'added'       => [],
                'removed'     => [],
                'itemUpdated' => [],
                'stock'       => [],
            ];

            foreach ($changes as $c) {
                if (!is_array($c)) {
                    continue;
                }

                $type  = $c['type'] ?? null;
                $field = $c['field'] ?? null;
                $old   = $c['old'] ?? null;
                $new   = $c['new'] ?? null;

                if ($type === 'stock') {
                    $grouped['stock'][] = $c;
                } elseif ($type === 'added') {
                    $grouped['added'][] = $c;
                } elseif ($type === 'removed') {
                    $grouped['removed'][] = $c;
                } elseif ($type === 'updated') {
                    $grouped['itemUpdated'][] = $c;
                } elseif ($field && !$type) {
                    if ($old === null && $new !== null) {
                        $grouped['created'][] = $c;
                    } elseif ($new === null && $old !== null) {
                        $grouped['deleted'][] = $c;
                    } elseif ($old !== null && $new !== null) {
                        $grouped['updated'][] = $c;
                    }
                }
            }

            if (!empty($grouped['stock'])) {
                $parts[] = 'Perubahan stok';
                foreach ($grouped['stock'] as $c) {
                    $product = $c['product_name'] ?? '?';
                    $variant = $c['variant_name'] ?? '?';
                    $old     = $c['old'] ?? '';
                    $new     = $c['new'] ?? '';
                    $delta   = $c['delta'] ?? 0;
                    $signed  = ($delta > 0 ? '+' : '') . $delta;
                    $parts[] = "{$product} · {$variant} stok: {$old} → {$new} ({$signed})";
                    $parts[] = "{$old} -> {$new}";
                }
            }

            if (!empty($grouped['created'])) {
                $parts[] = 'Data dibuat';
                foreach ($grouped['created'] as $c) {
                    $field = $c['field'];
                    $label = self::FIELD_LABELS[$field] ?? $field;
                    $val   = ($c['new'] !== null && $c['new'] !== '') ? (string) $c['new'] : '—';
                    $parts[] = "{$label}: {$val}";
                    if ($label !== $field) {
                        $parts[] = "{$field}: {$val}";
                    }
                }
            }

            if (!empty($grouped['deleted'])) {
                $parts[] = 'Data sebelum dihapus';
                foreach ($grouped['deleted'] as $c) {
                    $field = $c['field'];
                    $label = self::FIELD_LABELS[$field] ?? $field;
                    $val   = ($c['old'] !== null && $c['old'] !== '') ? (string) $c['old'] : '—';
                    $parts[] = "{$label}: {$val}";
                    if ($label !== $field) {
                        $parts[] = "{$field}: {$val}";
                    }
                }
            }

            if (!empty($grouped['updated'])) {
                $parts[] = 'Perubahan data';
                foreach ($grouped['updated'] as $c) {
                    $field = $c['field'];
                    $label = self::FIELD_LABELS[$field] ?? $field;
                    $old   = (string) $c['old'];
                    $new   = (string) $c['new'];
                    $parts[] = "{$label}: {$old} → {$new}";
                    $parts[] = "{$old} -> {$new}";
                    if ($label !== $field) {
                        $parts[] = "{$field}: {$old} → {$new}";
                    }
                }
            }

            if (!empty($grouped['added'])) {
                $parts[] = 'Items added';
                foreach ($grouped['added'] as $c) {
                    $product = $c['product_name'] ?? '?';
                    $variant = $c['variant_name'] ?? '?';
                    $qty     = is_array($c['new'] ?? null) ? ($c['new']['qty'] ?? '') : '';
                    $isRet   = is_array($c['new'] ?? null) && ($c['new']['type'] ?? null) === 'Return';
                    $parts[] = "+ {$product} · {$variant} qty {$qty}" . ($isRet ? ' Return' : '');
                }
            }

            if (!empty($grouped['removed'])) {
                $parts[] = 'Items removed';
                foreach ($grouped['removed'] as $c) {
                    $product = $c['product_name'] ?? '?';
                    $variant = $c['variant_name'] ?? '?';
                    $isRet   = is_array($c['old'] ?? null) && ($c['old']['type'] ?? null) === 'Return';
                    $parts[] = "− {$product} · {$variant}" . ($isRet ? ' Return' : '');
                }
            }

            if (!empty($grouped['itemUpdated'])) {
                $parts[] = 'Items updated';
                foreach ($grouped['itemUpdated'] as $c) {
                    $product = $c['product_name'] ?? '?';
                    $variant = $c['variant_name'] ?? '?';
                    $field   = $c['field'] ?? '';
                    $old     = (string) ($c['old'] ?? '');
                    $new     = (string) ($c['new'] ?? '');
                    $parts[] = "{$product} · {$variant} {$field}: {$old} → {$new}";
                    $parts[] = "{$old} -> {$new}";
                }
            }
        }

        return implode(' ', $parts);
    }
}
