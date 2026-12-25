<?php

namespace App\Enums;

enum Role: string
{
    case Owner = 'owner';
    case SuperAdmin = 'super_admin'; // dibuat lewat perintah server; di dalam aplikasi diperlakukan seperti Owner + alat pemantauan
    case Manager = 'manager';
    case Chef = 'chef';
    case Inventory = 'inventory';
    case Cashier = 'cashier';
    case Waiter = 'waiter';   // mencatat pesanan seperti kasir, tanpa bayar
    case Kitchen = 'kitchen'; // layar Dapur (makanan)
    case Bar = 'bar';         // layar Bar (minuman)
}
