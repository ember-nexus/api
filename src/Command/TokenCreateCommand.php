<?php

declare(strict_types=1);

namespace App\Command;

use App\Exception\ProblemJsonException;
use App\Factory\Exception\Server500LogicErrorExceptionFactory;
use App\Helper\Regex;
use App\Security\TokenGenerator;
use App\Security\UserPasswordHasher;
use App\Service\CapabilityService;
use App\Service\ElementManager;
use App\Style\EmberNexusStyle;
use App\Trait\CommandInputTrait;
use App\Type\Uuid;
use EmberNexusBundle\Service\EmberNexusConfiguration;
use Laudis\Neo4j\Databags\Statement;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\OutputStyle;
use Syndesi\CypherEntityManager\Type\EntityManager as CypherEntityManager;

use function Safe\preg_match;

/**
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'token:create', description: 'Creates a new token for an user.')]
class TokenCreateCommand extends Command
{
    use CommandInputTrait;

    private OutputStyle $io;

    public function __construct(
        private ElementManager $elementManager,
        private CypherEntityManager $cypherEntityManager,
        private TokenGenerator $tokenGenerator,
        private UserPasswordHasher $userPasswordHasher,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private CapabilityService $capabilityService,
        private Server500LogicErrorExceptionFactory $server500LogicErrorExceptionFactory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(
            'identifier',
            InputArgument::REQUIRED,
            sprintf(
                'Unique identifier of the user (%s) or the user\'s UUID',
                $this->emberNexusConfiguration->getRegisterUniqueIdentifier()
            )
        );
        $this->addArgument('password', InputArgument::REQUIRED, 'Password of the user');
        $this->addOption('capability', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Capability of the token, e.g. index.manage; can be given multiple times. Tokens have no capabilities by default, the wildcard * can not be requested, and the user must hold the capabilities');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new EmberNexusStyle($input, $output);

        $this->io->title('Token Create');

        $identifier = $this->getStringArgument($input, 'identifier');

        if (preg_match(Regex::UUID, $identifier)) {
            $identifier = Uuid::fromString($identifier);
        } else {
            $res = $this->cypherEntityManager->getClient()->runStatement(
                Statement::create(
                    sprintf(
                        'MATCH (user:User {%s: $uniqueIdentifierValue}) RETURN user.id as id',
                        $this->emberNexusConfiguration->getRegisterUniqueIdentifier()
                    ),
                    [
                        'uniqueIdentifierValue' => $identifier,
                    ]
                )
            );
            if (0 === $res->count()) {
                $this->io->finalMessage(sprintf(
                    "Unable to find user with %s '%s'.",
                    $this->emberNexusConfiguration->getRegisterUniqueIdentifier(),
                    $identifier
                ));

                return Command::FAILURE;
            }
            if ($res->count() > 1) {
                $this->io->finalMessage(sprintf(
                    "Unexpectedly found multiple users for %s '%s'.",
                    $this->emberNexusConfiguration->getRegisterUniqueIdentifier(),
                    $identifier
                ));

                return Command::FAILURE;
            }
            $rawIdentifier = $res->first()->get('id');
            if (!is_string($rawIdentifier)) {
                throw $this->server500LogicErrorExceptionFactory->createFromTemplate(sprintf('Expected cypher response to return property id as string, not %s.', get_debug_type($rawIdentifier))); // @codeCoverageIgnore
            }
            $identifier = Uuid::fromString($rawIdentifier);
        }

        $user = $this->elementManager->getNode($identifier);

        if (!$user) {
            $this->io->finalMessage(sprintf(
                "Error: Unable to find user with id '%s'.",
                $identifier->toString()
            ));

            return Command::FAILURE;
        }

        $this->io->writeln(
            sprintf(
                "  Found user with identifier '<info>%s</info>', user's UUID is <info>%s</info>.",
                $this->getStringArgument($input, 'identifier'),
                $identifier->toString()
            )
        );

        $this->io->newLine();

        if (!$user->hasProperty('_passwordHash')) {
            $this->io->finalMessage(sprintf(
                "Error: User with id '%s' does not have property _passwordHash set, which is required for login.",
                $identifier->toString()
            ));

            return Command::FAILURE;
        }

        if (!$this->userPasswordHasher->verifyPassword($this->getStringArgument($input, 'password'), $user->getStringProperty('_passwordHash'))) {
            $this->io->finalMessage(sprintf(
                "Error: Provided password for user with id '%s' is incorrect, unable to login.",
                $identifier->toString()
            ));

            return Command::FAILURE;
        }

        try {
            /** @psalm-suppress RedundantCast phpstan only knows mixed here */
            $capabilities = $this->capabilityService->validateRequestedTokenCapabilities(array_values((array) $input->getOption('capability')), $identifier);
        } catch (ProblemJsonException $exception) {
            $this->io->finalMessage(sprintf('Error: %s', $exception->getDetail()));

            return Command::FAILURE;
        }

        $token = $this->tokenGenerator->createNewToken($identifier, [], null, $capabilities);

        $this->io->finalMessage(
            sprintf(
                'Successfully created new token: <info>%s</info> .',
                $token
            )
        );

        return Command::SUCCESS;
    }
}
