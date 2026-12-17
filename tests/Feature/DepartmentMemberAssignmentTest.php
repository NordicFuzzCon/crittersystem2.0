<?php

namespace App\Tests\Feature;

use App\Entity\Department;
use App\Entity\Group;
use App\Entity\Privilege;
use App\Entity\SsoGroupMapping;
use App\Entity\User;
use App\Entity\UserGroupAssignment;
use App\Enum\DepartmentPosition;
use App\Service\DepartmentMemberService;
use App\Tests\DatabaseWebTestCase;

/**
 * Department staffing: an admin or sub-admin places users in departments and moves them between
 * positions, including users provisioned through SSO.
 */
final class DepartmentMemberAssignmentTest extends DatabaseWebTestCase
{
    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();

        $this->department = new Department('Art Show', 'art-show');
        $this->em->persist($this->department);
        foreach (DepartmentPosition::cases() as $position) {
            $this->em->persist(new Group($position->label(), $position->groupSlug(), 'ROLE_STAFF'));
        }
        $this->em->flush();
    }

    private function loginSubAdmin(): void
    {
        $group = new Group('Sub admins', 'subs', 'ROLE_SUBADMIN');
        foreach (['department:view', 'department:member:manage'] as $name) {
            $privilege = new Privilege($name);
            $this->em->persist($privilege);
            $group->addPrivilege($privilege);
        }
        $this->em->persist($group);

        $user = new User();
        $user->setName('subby')->setEmail('subby@example.com')->setApiKey(bin2hex(random_bytes(16)))->setPassword('x');
        $user->addGroup($group);
        $user->completeOnboarding();
        $this->em->persist($user);
        $this->em->flush();

        $this->client->loginUser($user);
    }

    private function scopedManager(): User
    {
        $privilege = new Privilege('department:member:manage');
        $group = new Group('Department A managers', 'department-a-managers', 'ROLE_STAFF');
        $this->em->persist($privilege);
        $group->addPrivilege($privilege);
        $this->em->persist($group);

        $manager = new User();
        $manager->setName('department-a-manager')
            ->setEmail('department-a-manager@example.com')
            ->setApiKey(bin2hex(random_bytes(16)))
            ->setPassword('x');
        $manager->completeOnboarding();
        $this->em->persist($manager);
        $this->em->persist($manager->assignGroup($group, $this->department));
        $this->em->flush();

        return $manager;
    }

    private function departmentB(): Department
    {
        $department = new Department('Registration', 'registration');
        $this->em->persist($department);
        $this->em->flush();

        return $department;
    }

    /** @return list<array{id: int|null, user: string, group: string, expiresAt: ?string}> */
    private function assignmentSnapshot(Department $department): array
    {
        $assignments = $this->em->getRepository(UserGroupAssignment::class)->findBy(['department' => $department]);
        $snapshot = array_map(static fn (UserGroupAssignment $assignment): array => [
            'id' => $assignment->getId(),
            'user' => (string) $assignment->getUser()->getUuid(),
            'group' => $assignment->getGroup()->getSlug(),
            'expiresAt' => $assignment->getExpiresAt()?->format(DATE_ATOM),
        ], $assignments);
        usort($snapshot, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);

        return $snapshot;
    }

    private function member(string $name, bool $sso = false): User
    {
        $user = new User();
        $user->setName($name)->setEmail($name.'@example.com')->setApiKey(bin2hex(random_bytes(16)))->setPassword('x');
        if ($sso) {
            $user->setAccountSource(User::SOURCE_SSO)->setSsoUserId('sub-'.$name)->setSsoProvider('oidc');
        }
        $user->completeOnboarding();
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function positions(): DepartmentMemberService
    {
        return static::getContainer()->get(DepartmentMemberService::class);
    }

    private function showUrl(): string
    {
        return '/departments/'.$this->department->getUuid();
    }

    private function mapDepartmentToSso(): void
    {
        $this->em->persist((new SsoGroupMapping('group-'.bin2hex(random_bytes(4))))
            ->setName($this->department->getName())
            ->setDepartment($this->department));
        $this->em->flush();
    }

    /** CSRF tokens are bound to the session, so they are read back off the rendered page. */
    private function token(string $formAction): string
    {
        $crawler = $this->client->request('GET', $this->showUrl());

        return $crawler->filter(sprintf('form[action="%s"] input[name="_token"]', $formAction))->first()->attr('value');
    }

    public function testSubAdminAddsAMemberAsDepartmentManager(): void
    {
        $this->loginSubAdmin();
        $user = $this->member('alice');

        $action = $this->showUrl().'/members/add';
        $this->client->request('POST', $action, [
            '_token' => $this->token($action),
            'user' => $user->getUuid(),
            'position' => DepartmentPosition::MANAGER->value,
        ]);

        self::assertResponseRedirects($this->showUrl());
        self::assertSame(DepartmentPosition::MANAGER, $this->positions()->positionOf($this->department, $user));
    }

    public function testPositionCanBeChangedAfterwards(): void
    {
        $this->loginSubAdmin();
        $user = $this->member('bob');
        $this->positions()->setPosition($this->department, $user, DepartmentPosition::STAFF);

        $action = $this->showUrl().'/members/'.$user->getUuid().'/position';
        $this->client->request('POST', $action, [
            '_token' => $this->token($action),
            'position' => DepartmentPosition::SHIFT_MANAGER->value,
        ]);

        self::assertResponseRedirects($this->showUrl());
        self::assertSame(DepartmentPosition::SHIFT_MANAGER, $this->positions()->positionOf($this->department, $user));
    }

    public function testAnSsoUsersPositionCanBeChanged(): void
    {
        $this->loginSubAdmin();
        $user = $this->member('carol', sso: true);
        $this->positions()->setPosition($this->department, $user, DepartmentPosition::STAFF);

        $action = $this->showUrl().'/members/'.$user->getUuid().'/position';
        $crawler = $this->client->request('GET', $this->showUrl());
        $forms = $crawler->filter(sprintf('form[action="%s"]', $action));
        self::assertGreaterThan(0, $forms->count(), 'position forms are offered');
        $form = $forms->first();

        $token = $form->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', $action, [
            '_token' => $token,
            'position' => DepartmentPosition::MANAGER->value,
        ]);

        self::assertResponseRedirects($this->showUrl());
        self::assertSame(
            DepartmentPosition::MANAGER,
            $this->positions()->positionOf($this->department, $user),
            "a manager can change an SSO-managed member's department position",
        );
    }

    public function testMappedSsoDepartmentRejectsManualSsoPositionChange(): void
    {
        $this->loginSubAdmin();
        $user = $this->member('mapped-position', sso: true);
        $this->positions()->setPosition($this->department, $user, DepartmentPosition::STAFF);

        $action = $this->showUrl().'/members/'.$user->getUuid().'/position';
        $token = $this->token($action);
        $this->mapDepartmentToSso();
        $crawler = $this->client->request('GET', $this->showUrl());
        self::assertCount(0, $crawler->filter(sprintf('form[action="%s"]', $action)));

        $this->client->request('POST', $action, [
            '_token' => $token,
            'position' => DepartmentPosition::MANAGER->value,
        ]);

        self::assertResponseRedirects($this->showUrl());
        self::assertSame(DepartmentPosition::STAFF, $this->positions()->positionOf($this->department, $user));
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'SSO-provisioned positions are set by the identity provider.');
    }

    public function testMappedSsoDepartmentRejectsManualSsoMemberRemoval(): void
    {
        $this->loginSubAdmin();
        $user = $this->member('mapped-removal', sso: true);
        $this->positions()->setPosition($this->department, $user, DepartmentPosition::STAFF);

        $action = $this->showUrl().'/members/'.$user->getUuid().'/remove';
        $token = $this->token($action);
        $this->mapDepartmentToSso();
        $this->client->request('POST', $action, [
            '_token' => $token,
        ]);

        self::assertResponseRedirects($this->showUrl());
        self::assertSame(DepartmentPosition::STAFF, $this->positions()->positionOf($this->department, $user));
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'SSO-provisioned memberships cannot be removed here.');
    }

    public function testMappedSsoDepartmentRejectsManualSsoMemberAddition(): void
    {
        $this->loginSubAdmin();
        $user = $this->member('mapped-add', sso: true);
        $action = $this->showUrl().'/members/add';
        $token = $this->token($action);
        $this->mapDepartmentToSso();
        $this->client->request('POST', $action, [
            '_token' => $token,
            'user' => $user->getUuid(),
            'position' => DepartmentPosition::STAFF->value,
        ]);

        self::assertResponseRedirects($this->showUrl());
        self::assertNull($this->positions()->positionOf($this->department, $user));
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'SSO-provisioned users are placed by the identity provider.');
    }

    public function testAMemberWithoutTheManagePrivilegeIsDenied(): void
    {
        $group = new Group('Plain staff', 'plain', 'ROLE_STAFF');
        $this->em->persist($group);
        $actor = new User();
        $actor->setName('nobody')->setEmail('nobody@example.com')->setApiKey(bin2hex(random_bytes(16)))->setPassword('x');
        $actor->addGroup($group);
        $actor->completeOnboarding();
        $this->em->persist($actor);
        $this->em->flush();
        $this->client->loginUser($actor);

        $user = $this->member('dave');
        $this->client->request('POST', $this->showUrl().'/members/add', [
            '_token' => 'forged',
            'user' => $user->getUuid(),
            'position' => DepartmentPosition::STAFF->value,
        ]);

        self::assertResponseStatusCodeSame(403, 'authorization is checked before the token');
        self::assertNull($this->positions()->positionOf($this->department, $user));
    }

    public function testDepartmentManagerCannotChangeAnotherDepartmentsMembers(): void
    {
        $manager = $this->scopedManager();
        $departmentB = $this->departmentB();
        $target = $this->member('department-b-member');
        $this->positions()->setPosition($departmentB, $target, DepartmentPosition::STAFF);
        $this->client->loginUser($manager);

        $departmentAUrl = $this->showUrl();
        $departmentBUrl = '/departments/'.$departmentB->getUuid();
        $departmentBId = $departmentB->getId();
        $before = $this->assignmentSnapshot($departmentB);

        $departmentPage = $this->client->request('GET', $departmentBUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $departmentPage->filter('form[action$="/members/add"]'));

        $this->client->request('GET', $departmentAUrl.'/assignable-search?q=department');
        self::assertResponseIsSuccessful('the fixture manager has permission in department A');

        $this->client->request('POST', $departmentBUrl.'/members/add', [
            '_token' => 'invalid',
            'user' => $target->getUuid(),
            'position' => DepartmentPosition::STAFF->value,
        ]);
        self::assertResponseStatusCodeSame(403, 'adding a member is scoped to the target department');

        $this->client->request('POST', $departmentBUrl.'/members/'.$target->getUuid().'/position', [
            '_token' => 'invalid',
            'position' => DepartmentPosition::MANAGER->value,
        ]);
        self::assertResponseStatusCodeSame(403, 'changing a position is scoped to the target department');

        $this->client->request('POST', $departmentBUrl.'/members/'.$target->getUuid().'/remove', [
            '_token' => 'invalid',
        ]);
        self::assertResponseStatusCodeSame(403, 'removing a member is scoped to the target department');

        $this->em->clear();
        $reloadedDepartmentB = $this->em->getRepository(Department::class)->find($departmentBId);
        self::assertInstanceOf(Department::class, $reloadedDepartmentB);
        self::assertSame($before, $this->assignmentSnapshot($reloadedDepartmentB));
    }

    public function testDepartmentManagerCannotAssignThemselvesInAnotherDepartment(): void
    {
        $manager = $this->scopedManager();
        $departmentB = $this->departmentB();
        $target = $this->member('department-b-member');
        $this->positions()->setPosition($departmentB, $target, DepartmentPosition::STAFF);
        $this->client->loginUser($manager);

        $departmentBUrl = '/departments/'.$departmentB->getUuid();
        $departmentBId = $departmentB->getId();
        $before = $this->assignmentSnapshot($departmentB);

        $this->client->request('POST', $departmentBUrl.'/members/'.$manager->getUuid().'/position', [
            '_token' => 'invalid',
            'position' => DepartmentPosition::MANAGER->value,
        ]);

        self::assertResponseStatusCodeSame(403);
        $this->em->clear();
        $reloadedDepartmentB = $this->em->getRepository(Department::class)->find($departmentBId);
        self::assertInstanceOf(Department::class, $reloadedDepartmentB);
        self::assertSame($before, $this->assignmentSnapshot($reloadedDepartmentB));
    }

    public function testDepartmentManagerCannotPromoteThemselvesThroughAddMember(): void
    {
        $manager = $this->scopedManager();
        $this->positions()->setPosition($this->department, $manager, DepartmentPosition::STAFF);
        $this->client->loginUser($manager);

        $action = $this->showUrl().'/members/add';
        $this->client->request('POST', $action, [
            '_token' => $this->token($action),
            'user' => $manager->getUuid(),
            'position' => DepartmentPosition::MANAGER->value,
        ]);

        self::assertResponseRedirects($this->showUrl());
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'You cannot change your own position.');
        self::assertSame(DepartmentPosition::STAFF, $this->positions()->positionOf($this->department, $manager));
    }

    public function testDepartmentAssignableSearchIsScopedToManagersDepartment(): void
    {
        $manager = $this->scopedManager();
        $departmentB = $this->departmentB();
        $this->client->loginUser($manager);

        $this->client->request('GET', $this->showUrl().'/assignable-search?q=member');
        self::assertResponseIsSuccessful('the manager can search in department A');

        $this->client->request('GET', '/departments/'.$departmentB->getUuid().'/assignable-search?q=member');
        self::assertResponseStatusCodeSame(403);
    }
}
