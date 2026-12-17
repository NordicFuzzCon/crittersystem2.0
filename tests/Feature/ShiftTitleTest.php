<?php

namespace App\Tests\Feature;

use App\Entity\Department;
use App\Entity\Group;
use App\Entity\Privilege;
use App\Entity\Shift;
use App\Entity\ShiftTask;
use App\Entity\User;
use App\Enum\ShiftState;
use App\Tests\DatabaseWebTestCase;
use App\Tests\Support\ShiftScenario;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The shift title: it is authored in the planner and read back on the
 * volunteer-facing surfaces, the public API and the calendar feed.
 */
final class ShiftTitleTest extends DatabaseWebTestCase
{
    private Department $dept;

    private function loginManager(): Department
    {
        $group = new Group('Managers', 'mgr-'.bin2hex(random_bytes(2)), 'ROLE_STAFF');
        foreach (['manageshifts:view', 'shift:manage'] as $p) {
            $priv = new Privilege($p);
            $this->em->persist($priv);
            $group->addPrivilege($priv);
        }
        $this->em->persist($group);

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User();
        $user->setName('mgr')->setEmail('mgr@example.com')->setApiKey(bin2hex(random_bytes(16)));
        $user->setPassword($hasher->hashPassword($user, 'secret123'));
        $user->addGroup($group);
        $user->completeOnboarding();
        $this->em->persist($user);

        $dept = new Department('Logistics', 'logistics');
        $this->em->persist($dept);
        $this->em->flush();

        $this->client->loginUser($user);

        return $this->dept = $dept;
    }

    private function task(): ShiftTask
    {
        $task = new ShiftTask('Briefing');
        $task->setDepartment($this->dept);
        $this->em->persist($task);
        $this->em->flush();

        return $task;
    }

    private function draft(?string $title = null): Shift
    {
        $shift = (new Shift())->setTitle($title)
            ->setStartsAt(new \DateTimeImmutable('2026-06-01 10:00'))
            ->setEndsAt(new \DateTimeImmutable('2026-06-01 12:00'))
            ->setDepartment($this->dept)
            ->setState(ShiftState::DRAFT);
        $this->em->persist($shift);
        $this->em->flush();

        return $shift;
    }

    private function editToken(): string
    {
        $crawler = $this->client->request('GET', '/manage-shifts/planner?department='.$this->dept->getUuid());

        return $crawler->filter('.planner')->attr('data-planner-edit-token-value');
    }

    private function reload(Shift $shift): Shift
    {
        $this->em->clear();

        return $this->em->getRepository(Shift::class)->find($shift->getId());
    }

    public function testPlannerRejectsAnOverlongTitle(): void
    {
        $this->loginManager();
        $shift = $this->draft('Short.');

        $this->client->request('POST', '/manage-shifts/planner/shift/'.$shift->getUuid().'/edit', [
            '_token' => $this->editToken(),
            'title' => str_repeat('a', Shift::TITLE_MAX_LENGTH + 1),
        ]);

        self::assertFalse(json_decode((string) $this->client->getResponse()->getContent(), true)['ok']);
        self::assertSame('Short.', $this->reload($shift)->getTitle(), 'a rejected edit leaves the shift untouched');
    }
}