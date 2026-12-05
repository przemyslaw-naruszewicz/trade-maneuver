<?php

declare(strict_types=1);

namespace TradeManeuver\Trading\Infrastructure\Operator;

use Illuminate\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Seeder;
use RuntimeException;
use SensitiveParameter;
use TradeManeuver\Trading\Application\Operator\Command\CreateOperator\CreateOperatorCommand;
use TradeManeuver\Trading\Application\Operator\Command\EnrolOperatorTotp\EnrolOperatorTotpCommand;
use TradeManeuver\Trading\Application\Port\CommandBusInterface;
use TradeManeuver\Trading\Application\Port\TotpAuthenticatorInterface;
use TradeManeuver\Trading\Domain\Operator\ValueObject\OperatorEmail;
use TradeManeuver\Trading\Domain\Operator\ValueObject\TotpSecret;
use TradeManeuver\Trading\Domain\Operator\ValueObject\TotpTimestep;

/**
 * Creates the operator account that the browser tests log in with. bin/e2e runs it on the e2e database only. The
 * browser tests compute TOTP codes from the fixed secret.
 */
final class BrowserTestOperatorSeeder extends Seeder
{
    public const string EMAIL = 'operator@example.test';

    private const string PASSWORD = 'a-browser-test-operator-password';

    private const string TOTP_SECRET = 'DEMODEMODEMODEMODEMODEMODEMODEMO';

    /** The account's password and TOTP secret are in the repository, so it exists only in test databases. */
    private const array ALLOWED_DATABASES = ['trade_maneuver_e2e', 'trade_maneuver_testing'];

    public function run(DatabaseManager $database, CommandBusInterface $commandBus, Container $container): void
    {
        // The connection's configuration includes the database that DB_URL names.
        if (! in_array($database->connection()->getConfig('database'), self::ALLOWED_DATABASES, true)) {
            throw new RuntimeException(
                'The browser-test operator account is seeded only into '.implode(' or ', self::ALLOWED_DATABASES).'.',
            );
        }

        $actor = 'seeder:'.self::class;
        $commandBus->dispatch(new CreateOperatorCommand($actor, self::EMAIL, self::PASSWORD));
        $this->bindTheFixedTotpSecret($container);
        try {
            $commandBus->dispatch(new EnrolOperatorTotpCommand($actor, self::EMAIL));
        } finally {
            // The application's own authenticator generates every later secret.
            $container->forgetInstance(TotpAuthenticatorInterface::class);
        }
    }

    /**
     * Binds an authenticator that generates the fixed secret and leaves everything else to the application's own.
     */
    private function bindTheFixedTotpSecret(Container $container): void
    {
        $authenticator = $container->make(TotpAuthenticatorInterface::class);
        $container->instance(TotpAuthenticatorInterface::class, new readonly class ($authenticator, new TotpSecret(self::TOTP_SECRET)) implements TotpAuthenticatorInterface
        {
            public function __construct(private TotpAuthenticatorInterface $authenticator, private TotpSecret $secret) {}

            public function generateSecret(): TotpSecret
            {
                return $this->secret;
            }

            public function provisioningUri(OperatorEmail $email, TotpSecret $secret): string
            {
                return $this->authenticator->provisioningUri($email, $secret);
            }

            public function matchingTimestep(TotpSecret $secret, #[SensitiveParameter] string $code): ?TotpTimestep
            {
                return $this->authenticator->matchingTimestep($secret, $code);
            }
        });

    }
}
