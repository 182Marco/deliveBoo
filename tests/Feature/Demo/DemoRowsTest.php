<?php

namespace Tests\Feature\Demo;

use App\Demo\DemoLock;
use App\Demo\DemoRows;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Tests\TestCase;

// Ownership of the demo rows (§9.3), the shared lock (§9.8) and users.last_login_at (§9.14)
class DemoRowsTest extends TestCase
{
    use RefreshDatabase;

    /** three orders with order lines: one demo, one legacy 2021, one written by a person */
    private function orders(): array
    {
        $ids = DB::table('orders')->whereIn('id', DB::table('order_plate')->select('order_id'))
            ->orderBy('id')->limit(3)->pluck('id')->all();
        $this->assertCount(3, $ids);
        [$demo, $legacy, $real] = $ids;
        $old = '2020-01-01 12:00:00';
        DB::table('orders')->where('id', $demo)->update(['demo_key' => 'ord:test:1', 'created_at' => $old]);
        DB::table('orders')->where('id', $legacy)->update(['demo_key' => 'legacy:1', 'created_at' => $old]);
        DB::table('orders')->where('id', $real)->update(['demo_key' => null, 'created_at' => $old]);

        return [$demo, $legacy, $real];
    }

    public function testUpdatesAndDeletesNeverReachRowsWithoutDemoKey()
    {
        [$demo, $legacy, $real] = $this->orders();
        $all = fn ($q) => $q->whereIn('orders.id', [$demo, $legacy, $real]);

        $this->assertSame(2, DemoRows::update('orders', $all, ['customer_address' => 'demo']));
        $this->assertNotSame('demo', DB::table('orders')->where('id', $real)->value('customer_address'));

        $before = CarbonImmutable::parse('2021-01-01');
        $this->assertSame([$demo], DemoRows::prunable('orders', $before)->whereIn('orders.id', [$demo, $legacy, $real])->pluck('id')->all());
        $this->assertSame([], DemoRows::prunable('orders', CarbonImmutable::parse('2019-01-01'))->whereIn('orders.id', [$demo])->pluck('id')->all());

        $lines = fn ($id) => DB::table('order_plate')->where('order_id', $id)->count();
        $realLines = $lines($real);
        $this->assertGreaterThan(0, DemoRows::deleteChildren('order_plate', 'order_id', 'orders', fn ($q) => $q->where('orders.id', $demo)));
        $this->assertSame(0, $lines($demo));
        $this->assertSame($realLines, $lines($real));

        $this->assertSame(2, DemoRows::delete('orders', $all));
        $this->assertTrue(DB::table('orders')->where('id', $real)->exists());
    }

    public function testRefusesTablesWithoutDemoKey()
    {
        $this->expectException(InvalidArgumentException::class);
        DemoRows::query('order_plate');
    }

    public function testNoCodeEmptiesTablesOutsideDemoRows()
    {
        $offending = [];
        foreach (File::allFiles(app_path('Demo')) as $file) {
            // code only: comments may name the forbidden commands
            $code = implode('', array_map(
                fn ($token) => is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token,
                token_get_all($file->getContents()),
            ));
            if (preg_match('/->truncate\(|migrate:fresh|db:wipe/', $code)) {
                $offending[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $offending);
    }

    public function testLockIsExclusiveUntilReleasedOrExpired()
    {
        CarbonImmutable::setTestNow('2027-01-10 04:23:00');
        try {
            $this->assertTrue(DemoLock::acquire('cron'));
            $this->assertTrue(DemoLock::acquire('cron'), 'the holder can renew it');
            $this->assertFalse(DemoLock::acquire('deploy'));
            $this->assertSame('cron', DemoLock::holder()['owner']);

            $this->assertFalse(DemoLock::release('deploy'));
            $this->assertTrue(DemoLock::release('cron'));
            $this->assertNull(DemoLock::holder());
            $this->assertTrue(DemoLock::acquire('deploy', 30));

            // the lock of a dead job expires
            CarbonImmutable::setTestNow('2027-01-10 04:53:00');
            $this->assertNull(DemoLock::holder());
            $this->assertTrue(DemoLock::acquire('cron'));
            $this->assertFalse(DemoLock::acquireWaiting('deploy', 0));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function testLoginRecordsLastLoginWithoutTouchingUpdatedAt()
    {
        $user = User::where('role', User::CUSTOMER)->firstOrFail();
        DB::table('users')->where('id', $user->id)->update(['updated_at' => '2025-05-05 10:00:00', 'last_login_at' => null]);
        $user->refresh();

        CarbonImmutable::setTestNow('2027-02-03 08:00:00');
        try {
            Auth::login($user);
        } finally {
            CarbonImmutable::setTestNow();
        }

        $row = DB::table('users')->where('id', $user->id)->first();
        $this->assertSame('2027-02-03 08:00:00', $row->last_login_at);
        $this->assertSame('2025-05-05 10:00:00', $row->updated_at);
        $this->assertSame('2027-02-03 08:00:00', $user->last_login_at->toDateTimeString());
    }
}
