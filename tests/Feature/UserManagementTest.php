<?php

namespace App\Tests\Feature;

use App\Entity\Department;
use App\Entity\Group;
use App\Entity\InviteToken;
use App\Entity\Privilege;
use App\Entity\Settings;
use App\Entity\ShiftTask;
use App\Entity\User;
use App\Entity\UserGroupAssignment;
use App\Repository\ShiftRepository;
use App\Tests\DatabaseWebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class UserManagementTest extends DatabaseWebTestCase
{
    private function makeUser(string $name, ?string $role, array $privileges, bool $maskPii = false): User
    {
        $group = new Group('G'.$name, 'g-'.$name, $role);
        foreach ($privileges as $p) {
            $priv = new Privilege($p);
            $this->em->persist($priv);
            $group->addPrivilege($priv);
        }
        $this->em->persist($group);

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User();
        $user->setName($name)->setEmail($name.'@example.com')->setApiKey(bin2hex(random_bytes(16)));
        $user->setPassword($hasher->hashPassword($user, 'secret123'));
        $user->setSettings(new Settings($user));
        $user->addGroup($group);
        $user->completeOnboarding();
        if ($role === 'ROLE_ADMIN') { $user->setTotpSecret('JBSWY3DPEHPK3PXP')->setTwoFactorEnabled(true); }
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function departmentManagerGroup(): Group
    {
        $privileges = [new Privilege('manageshifts:view'), new Privilege('shift:manage')];
        $group = new Group('Department Manager', 'department-manager', 'ROLE_STAFF');
        foreach ($privileges as $privilege) {
            $this->em->persist($privilege);
            $group->addPrivilege($privilege);
        }
        $this->em->persist($group);

        return $group;
    }

    public function testAdminInvitesUserAndCreatesToken(): void
    {
        $this->client->loginUser($this->makeUser('boss', 'ROLE_ADMIN', ['global:admin']));

        $crawler = $this->client->request('GET', '/manage/users/invite');
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Send invitation')->form();
        $values = $form->getPhpValues();
        $values['user_invite']['username'] = 'newcomer';
        $values['user_invite']['email'] = 'newcomer@example.com';
        $this->client->request('POST', $form->getUri(), $values);
        self::assertResponseRedirects('/manage/users');

        $invited = $this->em->getRepository(User::class)->findOneBy(['name' => 'newcomer']);
        self::assertNotNull($invited);
        self::assertFalse($invited->isOnboardingCompleted());
        self::assertNotNull($this->em->getRepository(InviteToken::class)->findOneBy(['user' => $invited]));
    }

    public function testInviteCannotAssignDepartmentScopedGroupsGlobally(): void
    {
        $departmentManager = $this->departmentManagerGroup();
        $this->em->flush();
        $this->client->loginUser($this->makeUser('inviter', null, ['user:view', 'user:create', 'user:promote']));

        $crawler = $this->client->request('GET', '/manage/users/invite');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="user_invite[groups][]"][value="'.$departmentManager->getUuid().'"]');

        $form = $crawler->selectButton('Send invitation')->form();
        $values = $form->getPhpValues();
        $values['user_invite']['username'] = 'manager-invite';
        $values['user_invite']['email'] = 'manager-invite@example.com';
        $values['user_invite']['groups'] = [(string) $departmentManager->getUuid()];

        $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['name' => 'manager-invite']));
    }

    public function testInfoDeskAndSubAdminRemainAvailableForGlobalAssignment(): void
    {
        $infoDesk = new Group('Info Desk', 'info-desk', 'ROLE_STAFF');
        $boardView = new Privilege('board:view');
        $infoDesk->addPrivilege($boardView);
        $subAdmin = new Group('Sub Admin', 'sub-admin', 'ROLE_SUBADMIN');
        $shiftManage = new Privilege('shift:manage');
        $subAdmin->addPrivilege($shiftManage);
        $this->em->persist($boardView);
        $this->em->persist($shiftManage);
        $this->em->persist($infoDesk);
        $this->em->persist($subAdmin);
        $target = $this->makeUser('role-target', null, []);

        $this->client->loginUser($this->makeUser('role-editor', null, ['user:view', 'user:edit', 'user:promote']));
        $this->client->request('GET', '/manage/users/'.$target->getUuid().'/edit');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="groups[]"][value="'.$infoDesk->getUuid().'"]');
        self::assertSelectorNotExists('input[name="groups[]"][value="'.$subAdmin->getUuid().'"]');

        $this->client->loginUser($this->makeUser('role-admin', 'ROLE_ADMIN', ['global:admin']));
        $this->client->request('GET', '/manage/users/'.$target->getUuid().'/edit');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="groups[]"][value="'.$infoDesk->getUuid().'"]');
        self::assertSelectorExists('input[name="groups[]"][value="'.$subAdmin->getUuid().'"]');
    }

    public function testEditingScopedDepartmentManagerDoesNotWidenPlannerAccess(): void
    {
        $department = new Department('Logistics', 'logistics');
        $otherDepartment = new Department('Security', 'security');
        $unrelatedDepartment = new Department('Medical', 'medical');
        $departmentManager = $this->departmentManagerGroup();
        $volunteerGroup = new Group('Volunteer', 'volunteer', 'ROLE_STAFF');
        $shiftView = new Privilege('shift:view');
        $volunteerGroup->addPrivilege($shiftView);
        $task = new ShiftTask('Briefing');
        $task->setDepartment($department);
        $target = new User();
        $target->setName('scoped-manager')
            ->setEmail('scoped-manager@example.com')
            ->setApiKey(bin2hex(random_bytes(16)))
            ->setPassword('secret123');
        $target->completeOnboarding();
        $target->addGroup($volunteerGroup);
        $this->em->persist($department);
        $this->em->persist($otherDepartment);
        $this->em->persist($unrelatedDepartment);
        $this->em->persist($shiftView);
        $this->em->persist($volunteerGroup);
        $this->em->persist($task);
        $this->em->persist($target);
        $this->em->persist($target->assignGroup($departmentManager, $department));
        $this->em->persist($target->assignGroup($volunteerGroup, $otherDepartment));
        $this->em->flush();
        $targetId = $target->getId();
        $departmentId = $department->getId();
        $departmentUuid = (string) $department->getUuid();
        $otherDepartmentUuid = (string) $otherDepartment->getUuid();
        $unrelatedDepartmentUuid = (string) $unrelatedDepartment->getUuid();
        $departmentManagerUuid = (string) $departmentManager->getUuid();
        $volunteerUuid = (string) $volunteerGroup->getUuid();
        $taskUuid = (string) $task->getUuid();

        $this->client->loginUser($this->makeUser('editor', null, ['user:view', 'user:edit', 'user:promote']));
        $url = '/manage/users/'.$target->getUuid().'/edit';
        $crawler = $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="groups[]"][value="'.$departmentManagerUuid.'"]');
        $token = $crawler->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', $url, [
            '_token' => $token,
            'groups' => [$departmentManagerUuid, $volunteerUuid],
            'active' => '1',
        ]);

        self::assertResponseRedirects('/manage/users');
        $this->em->clear();
        $reloaded = $this->em->find(User::class, $targetId);
        self::assertNotNull($reloaded);
        $managerAssignments = array_values(array_filter(
            $reloaded->getGroupAssignments()->toArray(),
            static fn (UserGroupAssignment $assignment): bool => (string) $assignment->getGroup()->getUuid() === $departmentManagerUuid,
        ));
        self::assertCount(1, $managerAssignments);
        self::assertSame($departmentId, $managerAssignments[0]->getDepartment()?->getId());

        $this->client->loginUser($reloaded);
        $planner = $this->client->request('GET', '/manage-shifts/planner?department='.$departmentUuid);
        self::assertResponseIsSuccessful();
        $paintToken = $planner->filter('.planner')->attr('data-planner-paint-token-value');

        $this->client->request(
            'POST',
            '/manage-shifts/planner/paint',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode([
                '_token' => $paintToken,
                'department' => $departmentUuid,
                'audience' => 'department_staff',
                'task' => $taskUuid,
                'intervals' => [['start' => '2026-06-01T10:00:00', 'end' => '2026-06-01T11:00:00']],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        foreach ([$otherDepartmentUuid, $unrelatedDepartmentUuid] as $outOfScopeDepartmentUuid) {
            $this->client->request(
                'POST',
                '/manage-shifts/planner/paint',
                [],
                [],
                ['CONTENT_TYPE' => 'application/json'],
                json_encode([
                    '_token' => $paintToken,
                    'department' => $outOfScopeDepartmentUuid,
                ], JSON_THROW_ON_ERROR),
            );
            self::assertResponseStatusCodeSame(403);
        }
        self::assertCount(1, static::getContainer()->get(ShiftRepository::class)->findAll());
    }

    public function testExistingGlobalDepartmentManagerCanBeRemovedWithoutRemovingScopedAssignment(): void
    {
        $department = new Department('Logistics', 'logistics');
        $departmentManager = $this->departmentManagerGroup();
        $target = new User();
        $target->setName('scoped-global')
            ->setEmail('global-and-scoped-manager@example.com')
            ->setApiKey(bin2hex(random_bytes(16)))
            ->setPassword('secret123');
        $target->completeOnboarding();
        $this->em->persist($department);
        $this->em->persist($target);
        $this->em->persist($target->assignGroup($departmentManager, $department));
        $target->addGroup($departmentManager);
        $this->em->flush();
        $targetId = $target->getId();
        $departmentId = $department->getId();
        $departmentManagerUuid = (string) $departmentManager->getUuid();

        $this->client->loginUser($this->makeUser('global-role-editor', null, ['user:view', 'user:edit', 'user:promote']));
        $url = '/manage/users/'.$target->getUuid().'/edit';
        $crawler = $this->client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="groups[]"][value="'.$departmentManagerUuid.'"]:checked');
        $token = $crawler->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', $url, [
            '_token' => $token,
            'groups' => [],
            'active' => '1',
        ]);

        self::assertResponseRedirects('/manage/users');
        $this->em->clear();
        $reloaded = $this->em->find(User::class, $targetId);
        self::assertNotNull($reloaded);
        $managerAssignments = array_values(array_filter(
            $reloaded->getGroupAssignments()->toArray(),
            static fn (UserGroupAssignment $assignment): bool => (string) $assignment->getGroup()->getUuid() === $departmentManagerUuid,
        ));
        self::assertCount(1, $managerAssignments);
        self::assertSame($departmentId, $managerAssignments[0]->getDepartment()?->getId());
    }

    public function testUserEditRequiresCsrfToken(): void
    {
        $target = $this->makeUser('csrf-target', null, []);
        $targetId = $target->getId();
        $this->client->loginUser($this->makeUser('csrf-editor', null, ['user:view', 'user:edit', 'user:promote']));

        $this->client->request('POST', '/manage/users/'.$target->getUuid().'/edit', [
            'active' => '1',
        ]);

        self::assertResponseStatusCodeSame(403);
        $this->em->clear();
        $reloaded = $this->em->find(User::class, $targetId);
        self::assertNotNull($reloaded);
        self::assertNull($reloaded->getState());
    }

    /** Following an invite starts onboarding and consumes the token, so the link works only once. */
    public function testAcceptingInviteLogsInAndStartsOnboarding(): void
    {
        $user = new User();
        $user->setName('invitee')->setEmail('invitee@example.com')->setApiKey(bin2hex(random_bytes(16)))->setPassword('x');
        $user->setSettings(new Settings($user));
        $token = new InviteToken($user, 'invite-token-123');
        $this->em->persist($user);
        $this->em->persist($token);
        $this->em->flush();

        $this->client->request('GET', '/invite/invite-token-123');
        self::assertResponseRedirects('/onboarding');

        $this->em->clear();
        self::assertNull($this->em->getRepository(InviteToken::class)->findOneBy(['token' => 'invite-token-123']));
    }

    /**
     * An expired invite answers 410. The expiry is forced by SQL and the identity map is dropped
     * afterwards, so the controller reads the stored row rather than the stale in-memory copy.
     */
    public function testExpiredInviteIsRejected(): void
    {
        $user = new User();
        $user->setName('late')->setEmail('late@example.com')->setApiKey(bin2hex(random_bytes(16)))->setPassword('x');
        $token = new InviteToken($user, 'expired-token');
        $this->em->persist($user);
        $this->em->persist($token);
        $this->em->flush();
        $this->em->getConnection()->executeStatement(
            'UPDATE invite_tokens SET expires_at = :old WHERE token = :t',
            ['old' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:sP'), 't' => 'expired-token'],
        );
        $this->em->clear();

        $this->client->request('GET', '/invite/expired-token');
        self::assertResponseStatusCodeSame(410);
    }

    /**
     * Email in the user list is masked for a viewer holding user:view but not user:pii:view. Holding
     * the privilege is not enough on its own either: a global admin without a fresh 2FA step-up
     * still sees it masked with a reveal offered, and only after stepping up does the raw address
     * appear.
     */
    public function testPiiMaskingInUserList(): void
    {
        $this->makeUser('victim', null, ['shift:view']);

        $this->client->loginUser($this->makeUser('subadmin', 'ROLE_SUBADMIN', ['user:view']));
        $this->client->request('GET', '/manage/users?q=victim');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('victim@example.com', $this->client->getResponse()->getContent());

        $this->client->loginUser($this->makeUser('root', 'ROLE_ADMIN', ['global:admin']));
        $this->client->request('GET', '/manage/users?q=victim');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('victim@example.com', $this->client->getResponse()->getContent());

        $session = $this->client->getRequest()->getSession();
        $session->set('_mfa_verified_at', time());
        $session->save();
        $this->client->request('GET', '/manage/users?q=victim');
        self::assertStringContainsString('victim@example.com', $this->client->getResponse()->getContent());
    }
}
