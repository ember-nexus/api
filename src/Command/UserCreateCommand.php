<?php

declare(strict_types=1);

namespace App\Command;

use App\Exception\ProblemJsonException;
use App\Security\UserPasswordHasher;
use App\Service\ElementManager;
use App\Service\UserRoleService;
use App\Style\EmberNexusStyle;
use App\Trait\CommandInputTrait;
use App\Type\NodeElement;
use App\Type\RoleAssignment;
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

/**
 * @psalm-suppress PropertyNotSetInConstructor $io
 */
#[AsCommand(name: 'user:create', description: 'Creates a new user.')]
class UserCreateCommand extends Command
{
    use CommandInputTrait;

    private OutputStyle $io;

    public function __construct(
        private ElementManager $elementManager,
        private CypherEntityManager $cypherEntityManager,
        private UserPasswordHasher $userPasswordHasher,
        private EmberNexusConfiguration $emberNexusConfiguration,
        private UserRoleService $userRoleService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(
            'identifier',
            InputArgument::REQUIRED,
            sprintf(
                'Identifier of the user, %s, must be unique',
                $this->emberNexusConfiguration->getRegisterUniqueIdentifier()
            )
        );
        $this->addArgument('password', InputArgument::REQUIRED, 'Password of the user');
        $this->addOption('role', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Role to assign to the user, can be given multiple times; roles are defined in the instance configuration');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->io = new EmberNexusStyle($input, $output);

        $this->io->title('User Create');

        $identifier = $this->getStringArgument($input, 'identifier');

        $res = $this->cypherEntityManager->getClient()->runStatement(
            Statement::create(
                sprintf(
                    'MATCH (user:User {%s: $uniqueIdentifierValue}) RETURN user',
                    $this->emberNexusConfiguration->getRegisterUniqueIdentifier()
                ),
                [
                    'uniqueIdentifierValue' => $identifier,
                ]
            )
        );
        if ($res->count() > 0) {
            $this->io->finalMessage(sprintf(
                "Unable to create new user with %s '%s', because %s is already in use.",
                $this->emberNexusConfiguration->getRegisterUniqueIdentifier(),
                $identifier,
                $this->emberNexusConfiguration->getRegisterUniqueIdentifier()
            ));

            return Command::FAILURE;
        }

        $roles = [];
        /** @psalm-suppress MixedAssignment */
        /** @psalm-suppress RedundantCast phpstan only knows mixed here */
        foreach ((array) $input->getOption('role') as $role) {
            /** @psalm-suppress TypeDoesNotContainType the input is not guaranteed at runtime */
            if (!is_string($role)) {
                throw $this->createInvalidInputException(sprintf("Expected option 'role' to contain strings, got %s.", get_debug_type($role)));
            }
            $roles[] = $role;
        }
        try {
            $assignments = $this->userRoleService->createInitialAssignments($roles, RoleAssignment::ISSUER_CLI);
        } catch (ProblemJsonException $exception) {
            $this->io->finalMessage(sprintf('Unable to create new user: %s', $exception->getDetail()));

            return Command::FAILURE;
        }

        $userId = Uuid::generate();

        $userNode = (new NodeElement())
            ->setLabel('User')
            ->addProperties([
                $this->emberNexusConfiguration->getRegisterUniqueIdentifier() => $identifier,
                '_passwordHash' => $this->userPasswordHasher->hashPassword($this->getStringArgument($input, 'password')),
            ])
            ->setId($userId);
        if (count($assignments) > 0) {
            $userNode->addProperty(UserRoleService::PROPERTY_NAME, $assignments);
        }

        $this->elementManager
            ->create($userNode)
            ->flush();

        $this->io->finalMessage(sprintf(
            "Created user with %s '<info>%s</info>' successfully, UUID is <info>%s</info>.",
            $this->emberNexusConfiguration->getRegisterUniqueIdentifier(),
            $identifier,
            $userId->toString()
        ));

        return Command::SUCCESS;
    }
}
