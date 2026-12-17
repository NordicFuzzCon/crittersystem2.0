<?php

namespace App\Tests\Feature;

use App\Entity\Department;
use App\Entity\DelegatedManagerRequest;
use App\Entity\Group;
use App\Entity\Privilege;
use App\Entity\User;
use App\Enum\DepartmentPosition;
use App\Service\DelegatedManagerService;
use App\Tests\DatabaseWebTestCase;

final class DelegatedManagerRequestTest extends DatabaseWebTestCase
{
    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();

        $this->department = new Department('Art Show', 'art-show');
        $this->em->persist($this->department);

        if ($this->em->getRepository(Group::class)->findOneBy(['slug' => DepartmentPosition::DELEGATED_SHIFT_MANAGER_SLUG]) === null) {
            $this->em->persist(new Group('Delegated shift managers', DepartmentPosition::DELEGATED_SHIFT_MANAGER_SLUG, 'ROLE_STAFF'));
        }

        $this->em->flush();
    }

    /** @param list<string> $privileges */
    private function scopedUser(string $name, array $privileges, Department $department): User
    {
        $suffix = bin2hex(random_bytes(4));
        $group = new Group('Scoped '.$name, 'scoped-'.$suffix, 'ROLE_STAFF');
        foreach ($privileges as $privilegeName) {
            $privilege = $this->em->getRepository(Privilege::class)->findOneBy(['name' => $privilegeName]) ?? new Privilege($privilegeName);
            $this->em->persist($privilege);
            $group->addPrivilege($privilege);
        }
        $this->em->persist($group);

        $user = new User();
        $user->setName($name)
            ->setEmail($name.'@example.com')
            ->setApiKey(bin2hex(random_bytes(16)))
            ->setPassword('x');
        $user->completeOnboarding();
        $this->em->persist($user);
        $this->em->persist($user->assignGroup($group, $department));
        $this->em->flush();

        return $user;
    }

    private function departmentMember(string $name, Department $department): User
    {
        $user = new User();
        $user->setName($name)
            ->setEmail($name.'@example.com')
            ->setApiKey(bin2hex(random_bytes(16)))
            ->setPassword('x');
        $user->completeOnboarding();
        $group = new Group('Member '.$name, 'member-'.bin2hex(random_bytes(4)), 'ROLE_USER');
        $this->em->persist($user);
        $this->em->persist($group);
        $this->em->persist($user->assignGroup($group, $department));
        $this->em->flush();

        return $user;
    }

    private function departmentB(): Department
    {
        $department = new Department('Registration', 'registration');
        $this->em->persist($department);
        $this->em->flush();

        return $department;
    }

    private function createRequest(Department $department, User $subject, ?User $requester): DelegatedManagerRequest
    {
        return static::getContainer()->get(DelegatedManagerService::class)->request($department, $subject, $requester);
    }

    private function departmentUrl(Department $department): string
    {
        return '/departments/'.$department->getUuid();
    }

    private function decisionAction(Department $department, DelegatedManagerRequest $request, string $decision): string
    {
        return $this->departmentUrl($department).'/delegated/'.$request->getUuid().'/'.$decision;
    }

    private function decisionToken(Department $department, DelegatedManagerRequest $request, string $decision): string
    {
        $crawler = $this->client->request('GET', $this->departmentUrl($department));
        self::assertResponseIsSuccessful();
        $form = $crawler->filter(sprintf('form[action="%s"]', $this->decisionAction($department, $request, $decision)))->first();

        return $form->filter('input[name="_token"]')->attr('value');
    }

    private function postDecision(Department $department, DelegatedManagerRequest $request, string $decision): void
    {
        $action = $this->decisionAction($department, $request, $decision);
        $this->client->request('POST', $action, [
            '_token' => $this->decisionToken($department, $request, $decision),
        ]);
    }

    private function reloadRequest(DelegatedManagerRequest $request): DelegatedManagerRequest
    {
        $id = $request->getId();
        $this->em->clear();

        $reloaded = $this->em->getRepository(DelegatedManagerRequest::class)->find($id);
        self::assertInstanceOf(DelegatedManagerRequest::class, $reloaded);

        return $reloaded;
    }

    public function testDepartmentApproverCanApproveAnotherUsersPendingRequest(): void
    {
        $approver = $this->scopedUser('approver', ['delegated:approve'], $this->department);
        $requester = $this->scopedUser('requester', ['shift:manage'], $this->department);
        $subject = $this->departmentMember('subject', $this->department);
        $request = $this->createRequest($this->department, $subject, $requester);
        $this->client->loginUser($approver);

        $this->postDecision($this->department, $request, 'approve');

        self::assertResponseRedirects($this->departmentUrl($this->department));
        self::assertSame(DelegatedManagerRequest::STATUS_APPROVED, $this->reloadRequest($request)->getStatus());
    }

    public function testRequestSubjectCannotApproveTheirOwnPendingRequest(): void
    {
        $subject = $this->scopedUser('subject', ['delegated:approve'], $this->department);
        $requester = $this->scopedUser('requester', ['shift:manage'], $this->department);
        $request = $this->createRequest($this->department, $subject, $requester);
        $this->client->loginUser($subject);

        $this->postDecision($this->department, $request, 'approve');

        self::assertResponseRedirects($this->departmentUrl($this->department));
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'You can not decide your own delegated request.');
        self::assertSame(DelegatedManagerRequest::STATUS_PENDING, $this->reloadRequest($request)->getStatus());
    }

    public function testDepartmentApproverCanRejectAnotherUsersPendingRequest(): void
    {
        $approver = $this->scopedUser('approver', ['delegated:approve'], $this->department);
        $requester = $this->scopedUser('requester', ['shift:manage'], $this->department);
        $subject = $this->departmentMember('subject', $this->department);
        $request = $this->createRequest($this->department, $subject, $requester);
        $this->client->loginUser($approver);

        $this->postDecision($this->department, $request, 'reject');

        self::assertResponseRedirects($this->departmentUrl($this->department));
        self::assertSame(DelegatedManagerRequest::STATUS_REJECTED, $this->reloadRequest($request)->getStatus());
    }

    public function testApproverFromAnotherDepartmentCannotDecideRequest(): void
    {
        $departmentB = $this->departmentB();
        $approver = $this->scopedUser('approver', ['delegated:approve'], $this->department);
        $requester = $this->scopedUser('requester', ['shift:manage'], $departmentB);
        $subject = $this->departmentMember('subject', $departmentB);
        $request = $this->createRequest($departmentB, $subject, $requester);
        $this->client->loginUser($approver);

        $this->client->request('POST', $this->decisionAction($departmentB, $request, 'approve'), [
            '_token' => 'invalid',
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(DelegatedManagerRequest::STATUS_PENDING, $this->reloadRequest($request)->getStatus());
    }

    public function testShiftManagerFromAnotherDepartmentCannotRequestDelegation(): void
    {
        $departmentB = $this->departmentB();
        $manager = $this->scopedUser('manager', ['shift:manage'], $this->department);
        $subject = $this->departmentMember('subject', $departmentB);
        $this->client->loginUser($manager);

        $this->client->request(
            'POST',
            $this->departmentUrl($departmentB).'/members/'.$subject->getUuid().'/request-delegated',
            ['_token' => 'invalid'],
        );

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->em->getRepository(DelegatedManagerRequest::class)->count([]));
    }
}
