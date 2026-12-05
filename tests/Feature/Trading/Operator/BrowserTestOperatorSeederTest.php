<?php

declare(strict_types=1);

namespace Tests\Feature\Trading\Operator;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Trading\RecordingCommandBus;
use Tests\TestCase;
use TradeManeuver\Trading\Application\Operator\Command\EnrolOperatorTotp\EnrolOperatorTotpCommand;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\CommandInterface;
use TradeManeuver\Trading\Application\Port\TotpAuthenticatorInterface;
use TradeManeuver\Trading\Infrastructure\Operator\BrowserTestOperatorSeeder;

final class BrowserTestOperatorSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_seeder_creates_the_one_operator_account_with_the_browser_test_e_mail_address_and_totp_secret(): void
    {
        $this->seed(BrowserTestOperatorSeeder::class);

        $this->assertDatabaseCount('trading_operators', 1);
        $operator = DB::table('trading_operators')->first();
        $this->assertNotNull($operator);
        $this->assertSame('operator@example.test', $operator->email);
        $this->assertIsString($operator->totp_secret);
        $this->assertSame('DEMODEMODEMODEMODEMODEMODEMODEMO', Crypt::decryptString($operator->totp_secret));
    }

    public function test_the_seeder_names_itself_as_the_actor_of_the_operator_account_creation(): void
    {
        $commandBus = new RecordingCommandBus($this->app->make(CommandBusInterface::class));
        $this->app->instance(CommandBusInterface::class, $commandBus);

        $this->seed(BrowserTestOperatorSeeder::class);

        $this->assertSame(['seeder:'.BrowserTestOperatorSeeder::class, 'seeder:'.BrowserTestOperatorSeeder::class], $commandBus->actors);
    }

    public function test_after_seeding_the_application_generates_its_own_totp_secrets_again(): void
    {
        $this->seed(BrowserTestOperatorSeeder::class);

        $this->assertNotSame('DEMODEMODEMODEMODEMODEMODEMODEMO', $this->app->make(TotpAuthenticatorInterface::class)->generateSecret()->toString());
    }

    public function test_after_a_failed_enrolment_the_application_generates_its_own_totp_secrets_again(): void
    {
        $commandBus = $this->app->make(CommandBusInterface::class);
        $this->app->instance(CommandBusInterface::class, new readonly class ($commandBus) implements CommandBusInterface
        {
            public function __construct(private CommandBusInterface $commandBus) {}

            public function dispatch(CommandInterface $command): mixed
            {
                if ($command instanceof EnrolOperatorTotpCommand) {
                    throw new RuntimeException('The enrolment failed for the test.');
                }

                return $this->commandBus->dispatch($command);
            }
        });

        try {
            $this->seed(BrowserTestOperatorSeeder::class);
            $this->fail('The seeder was expected to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The enrolment failed for the test.', $exception->getMessage());
        }

        $this->assertNotSame('DEMODEMODEMODEMODEMODEMODEMODEMO', $this->app->make(TotpAuthenticatorInterface::class)->generateSecret()->toString());
    }

    /**
     * Databases that do not exist, so that a seeder without the refusal cannot write to a real one.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function otherDatabases(): iterable
    {
        yield 'database name' => [['database' => 'trade_maneuver_other']];
        yield 'database URL' => [['url' => 'pgsql://trade_maneuver@postgres:5432/trade_maneuver_other']];
    }

    /**
     * @param  array<string, string>  $connectionSettings
     */
    #[DataProvider('otherDatabases')]
    public function test_the_seeder_refuses_a_database_other_than_the_browser_test_and_test_databases(
        array $connectionSettings,
    ): void {
        $refusal = $this->seedWithConnectionSettings($connectionSettings);

        $this->assertSame(
            'The browser-test operator account is seeded only into trade_maneuver_e2e or trade_maneuver_testing.',
            $refusal,
        );
        $this->assertDatabaseCount('trading_operators', 0);
    }

    /**
     * Seeds through a new connection with the settings, then returns to the test database.
     *
     * @param  array<string, string>  $connectionSettings
     * @return string|null the refusal, or null when the seeder ran
     */
    private function seedWithConnectionSettings(array $connectionSettings): ?string
    {
        $connection = 'database.connections.'.config('database.default');
        $testSettings = config($connection);
        config([$connection => [...$testSettings, ...$connectionSettings]]);
        DB::purge();

        try {
            $this->seed(BrowserTestOperatorSeeder::class);

            return null;
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        } finally {
            config([$connection => $testSettings]);
            DB::purge();
        }
    }
}
