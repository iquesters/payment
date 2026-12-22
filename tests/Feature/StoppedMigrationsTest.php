<?php

namespace Iquesters\Payment\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Testing\StopsMigrations;
use Iquesters\Payment\Tests\TestCase;

/** The data conversions of 22 Dec run again after they stopped halfway: nothing lost, nothing twice. */
class StoppedMigrationsTest extends TestCase
{
    use StopsMigrations;

    public function test_methods_and_receipts(): void
    {
        $migration = $this->migration('2026_12_22_000001_payment_json_to_columns');
        $migration->down();
        $settings = ['upi_id' => 'shop@upi', 'payee_name' => 'Shop', 'utr_field' => 'required'];
        $method = $this->oldRow('payment_methods', ['settings' => json_encode($settings)]);
        $data = [
            'title' => 'Tax invoice', 'seller' => ['name' => 'Shop', 'address' => 'Main road', 'gstin' => '19AAAAA0000A1Z5', 'gst_rate' => 18, 'sac' => '9995'],
            'lines' => [['description' => 'Ticket', 'quantity' => 2, 'total' => 200, 'full' => 200], ['description' => 'Meal', 'quantity' => 1, 'total' => 150, 'full' => 150]],
            'subtotal' => 350, 'discount' => 0, 'total' => 350, 'tax' => ['rate' => 18, 'taxable' => 296.61, 'cgst' => 26.7, 'sgst' => 26.69],
            'payment' => ['how' => 'UPI', 'reference' => 'ABC123', 'fee' => 0], 'paid_on' => '2026-12-01',
        ];
        $receipt = $this->oldRow('payment_receipts', ['data' => json_encode($data)]);

        $this->stopAndRunAgain($migration, '/drop.*`settings`/');
        $this->assertSame('shop@upi', DB::table('payment_methods')->where('id', $method)->value('upi_id'));

        $migration->down();
        $this->stopAndRunAgain($migration, '/drop.*`data`/');
        $this->assertSame(['Ticket', 'Meal'], DB::table('payment_receipt_lines')->where('receipt_id', $receipt)->orderBy('sort')->pluck('description')->all());
        $this->assertSame('ABC123', DB::table('payment_receipts')->where('id', $receipt)->value('paid_reference'));

        $migration->down();
        $this->assertEquals($settings, json_decode(DB::table('payment_methods')->where('id', $method)->value('settings'), true));
        $this->assertEquals($data, json_decode(DB::table('payment_receipts')->where('id', $receipt)->value('data'), true));
        $migration->up();
    }

    private function migration(string $name): object
    {
        return require __DIR__."/../../database/migrations/{$name}.php";
    }
}
