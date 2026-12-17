<?php

namespace App\Tests\Feature;

use App\Entity\Department;
use App\Entity\Group;
use App\Entity\NeededVolunteerType;
use App\Entity\Privilege;
use App\Entity\Shift;
use App\Entity\ShiftEntry;
use App\Entity\ShiftGroup;
use App\Entity\ShiftTask;
use App\Entity\User;
use App\Entity\VolunteerType;
use App\Enum\ShiftAudience;
use App\Enum\ShiftState;
use App\Tests\DatabaseWebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** Authorization and entity-copy guarantees for the planner duplicate endpoint. */
final class PlannerDuplicateTest extends DatabaseWebTestCase
{
    private Department $conops;
    private Department $registration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->conops = new Department('ConOps', 'conops-'.bin2hex(random_bytes(2)));
        $this->registration = new Department('Registration', 'registration-'.bin2hex(random_bytes(2)));
        $this->em->persist($this->conops);
        $this->em->persist($this->registration);
        $this->em->flush();
    }

    private function login(?Department $scope = null, array $privileges = ['shift:manage']): User
    {
        $suffix = bin2hex(random_bytes(4));
        $group = new Group('Manager '.$suffix, 'manager-'.$suffix, 'ROLE_STAFF');

        foreach ($privileges as $name) {
            $privilege = $this->em->getRepository(Privilege::class)->findOneBy(['name' => $name])
                ?? new Privilege($name);
            $this->em->persist($privilege);
            $group->addPrivilege($privilege);
        }
        $this->em->persist($group);

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User();
        $user->setName('manager-'.$suffix)
            ->setEmail('manager-'.$suffix.'@example.com')
            ->setApiKey(bin2hex(random_bytes(16)))
            ->setPassword($hasher->hashPassword($user, 'secret123'));
        $user->completeOnboarding();
        $this->em->persist($user);
        $this->em->persist($user->assignGroup($group, $scope));
        $this->em->flush();

        $this->client->loginUser($user);

        return $user;
    }

    private function plainUser(string $name): User
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User();
        $user->setName($name)
            ->setEmail(strtolower($name).'-'.bin2hex(random_bytes(3)).'@example.com')
            ->setApiKey(bin2hex(random_bytes(16)))
            ->setPassword($hasher->hashPassword($user, 'secret123'));
        $user->completeOnboarding();
        $this->em->persist($user);

        return $user;
    }

    private function editToken(): string
    {
        $crawler = $this->client->request('GET', '/manage-shifts/planner?department='.$this->conops->getUuid());

        return $crawler->filter('.planner')->attr('data-planner-edit-token-value');
    }

    private function sourceShift(User $owner): Shift
    {
        $type = new VolunteerType('Crew');
        $this->em->persist($type);

        $task = new ShiftTask('Briefing');
        $task->setDepartment($this->conops);
        $this->em->persist($task);

        $shift = (new Shift())
            ->setTitle('Source title')
            ->setDescription('Source description')
            ->setStartsAt(new \DateTimeImmutable('2026-06-01 10:00'))
            ->setEndsAt(new \DateTimeImmutable('2026-06-01 12:00'))
            ->setDepartment($this->conops)
            ->setShiftTask($task)
            ->setState(ShiftState::DRAFT)
            ->setAudience(ShiftAudience::DEPARTMENT_STAFF)
            ->setRequireCheckin(true)
            ->setUrl('https://example.com/source');
        $shift->setCreatedBy($owner)->setUpdatedBy($owner);

        $need = new NeededVolunteerType($type, 3);
        $shift->addNeededVolunteerType($need);
        $this->em->persist($need);

        $group = new ShiftGroup($this->conops, 'Source group');
        $this->em->persist($group);
        $shift->setShiftGroup($group);

        $entryUser = $this->plainUser('Entry volunteer');
        $entry = new ShiftEntry($shift, $type, $entryUser);
        $this->em->persist($entry);
        $this->em->persist($shift);
        $this->em->flush();

        return $shift;
    }

    public function testManagerFromAnotherDepartmentCannotDuplicate(): void
    {
        $owner = $this->login();
        $source = $this->sourceShift($owner);
        $before = $this->em->getRepository(Shift::class)->count([]);

        $this->client->loginUser($this->login($this->registration));
        $this->client->request('POST', '/manage-shifts/planner/shift/'.$source->getUuid().'/duplicate', [
            '_token' => 'anything',
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($before, $this->em->getRepository(Shift::class)->count([]));
    }

    public function testMissingCsrfTokenCannotDuplicate(): void
    {
        $owner = $this->login($this->conops);
        $source = $this->sourceShift($owner);
        $before = $this->em->getRepository(Shift::class)->count([]);
        $this->editToken();

        $this->client->request('POST', '/manage-shifts/planner/shift/'.$source->getUuid().'/duplicate');

        self::assertResponseStatusCodeSame(419);
        self::assertSame($before, $this->em->getRepository(Shift::class)->count([]));
    }

    public function testInvalidCsrfTokenCannotDuplicate(): void
    {
        $owner = $this->login($this->conops);
        $source = $this->sourceShift($owner);
        $before = $this->em->getRepository(Shift::class)->count([]);
        $this->editToken();

        $this->client->request('POST', '/manage-shifts/planner/shift/'.$source->getUuid().'/duplicate', [
            '_token' => 'invalid-token',
        ]);

        self::assertResponseStatusCodeSame(419);
        self::assertSame($before, $this->em->getRepository(Shift::class)->count([]));
    }

    public function testUserWithoutShiftManageCannotDuplicate(): void
    {
        $owner = $this->login($this->conops);
        $source = $this->sourceShift($owner);
        $before = $this->em->getRepository(Shift::class)->count([]);

        $this->client->loginUser($this->login($this->conops, []));
        $this->client->request('POST', '/manage-shifts/planner/shift/'.$source->getUuid().'/duplicate', [
            '_token' => 'anything',
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($before, $this->em->getRepository(Shift::class)->count([]));
    }

    public function testDuplicateCopiesShiftGraphWithoutEntriesOrGroup(): void
    {
        $actor = $this->login($this->conops);
        $sourceOwner = $this->plainUser('Original owner');
        $source = $this->sourceShift($sourceOwner);
        $sourceId = $source->getId();
        $sourceEntryCount = $source->getEntries()->count();
        $sourceNeed = $source->getNeededVolunteerTypes()->first();
        $sourceNeedTypeId = $sourceNeed->getVolunteerType()->getId();
        $sourceNeedCount = $sourceNeed->getCount();
        $sourceGroupId = $source->getShiftGroup()?->getId();

        $token = $this->editToken();
        $this->client->request('POST', '/manage-shifts/planner/shift/'.$source->getUuid().'/duplicate', [
            '_token' => $token,
        ]);

        self::assertResponseIsSuccessful();
        $this->em->clear();

        $repository = $this->em->getRepository(Shift::class);
        self::assertCount(2, $repository->findAll());

        $source = $repository->find($sourceId);
        self::assertNotNull($source);
        self::assertSame(ShiftState::DRAFT, $source->getState());
        self::assertSame($this->conops->getId(), $source->getDepartment()?->getId());
        self::assertSame($sourceEntryCount, $source->getEntries()->count());
        self::assertSame($sourceGroupId, $source->getShiftGroup()?->getId());
        self::assertSame($sourceNeedCount, $source->getNeededVolunteerTypes()->first()->getCount());
        self::assertSame($sourceNeedTypeId, $source->getNeededVolunteerTypes()->first()->getVolunteerType()->getId());
        self::assertSame('Source title', $source->getTitle());
        self::assertSame('Source description', $source->getDescription());
        self::assertSame('Original owner', $source->getCreatedBy()?->getName());

        $copy = null;
        foreach ($repository->findAll() as $shift) {
            if ($shift->getId() !== $sourceId) {
                $copy = $shift;
                break;
            }
        }

        self::assertNotNull($copy);
        self::assertSame(ShiftState::DRAFT, $copy->getState());
        self::assertSame($source->getDepartment()?->getId(), $copy->getDepartment()?->getId());
        self::assertSame('Source title', $copy->getTitle());
        self::assertSame('Source description', $copy->getDescription());
        self::assertCount(0, $copy->getEntries());
        self::assertNull($copy->getShiftGroup());
        self::assertSame($actor->getId(), $copy->getCreatedBy()?->getId());

        $copyNeed = $copy->getNeededVolunteerTypes()->first();
        self::assertNotFalse($copyNeed);
        self::assertSame($sourceNeedTypeId, $copyNeed->getVolunteerType()->getId());
        self::assertSame($sourceNeedCount, $copyNeed->getCount());

        self::assertSame($source->isRequireCheckin(), $copy->isRequireCheckin());
        self::assertSame($source->getUrl(), $copy->getUrl());
    }
}
