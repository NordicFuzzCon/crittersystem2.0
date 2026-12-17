<?php

namespace App\Service;

use App\Audit\AuditEvents;
use App\Audit\AuditLogger;
use App\Entity\Department;
use App\Entity\User;
use App\Enum\DepartmentPosition;
use App\Exception\SsoManagedDepartmentChangeException;
use App\Repository\GroupRepository;
use App\Repository\UserGroupAssignmentRepository;
use App\Service\Invite\RequestLinkService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Places users in departments and moves them between positions.
 *
 * A position is a department-scoped group assignment, so setting one swaps the positional group and
 * leaves everything else the user holds in that department untouched. Grants made here are permanent,
 * unlike the delegated shift-manager grant, which expires at teardown
 * ({@see DelegatedManagerService}).
 *
 * The identity provider owns SSO-managed users' memberships and positions in departments mapped
 * from SSO groups. Manual changes are allowed in departments with no SSO mapping.
 */
class DepartmentMemberService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly GroupRepository $groups,
        private readonly UserGroupAssignmentRepository $assignments,
        private readonly AuditLogger $audit,
        private readonly RequestLinkService $requestLinks,
    ) {
    }

    public function positionOf(Department $department, User $user): ?DepartmentPosition
    {
        $held = null;
        foreach ($this->assignments->findActiveByDepartment($department) as $assignment) {
            if ($assignment->getUser()->getId() !== $user->getId()) {
                continue;
            }
            $position = DepartmentPosition::fromGroupSlug($assignment->getGroup()->getSlug());
            if ($position !== null && ($held === null || $position->outranks($held))) {
                $held = $position;
            }
        }

        return $held;
    }

    public function setPosition(Department $department, User $user, DepartmentPosition $position): void
    {
        $this->assertManualChangeAllowed($department, $user);

        $group = $this->groups->findOneBySlug($position->groupSlug());
        if ($group === null) {
            return;
        }

        $held = false;
        foreach ($this->assignments->findActiveByDepartment($department) as $assignment) {
            if ($assignment->getUser()->getId() !== $user->getId()) {
                continue;
            }
            $slug = $assignment->getGroup()->getSlug();
            if ($slug === $position->groupSlug()) {
                $held = true;
            } elseif (\in_array($slug, DepartmentPosition::assignableSlugs(), true)) {
                $this->em->remove($assignment);
            }
        }

        if (!$held) {
            $user->assignGroup($group, $department);
        }
        $this->em->flush();

        $this->audit->log(AuditEvents::ACCESS_CONTROL, AuditEvents::GRANT, [
            'resourceType' => 'Department',
            'resourceId' => $department->getId(),
            'details' => ['user' => $user->getId(), 'position' => $position->value],
        ]);
    }

    /** Drop every department-scoped assignment the user holds here, whatever the group. */
    public function remove(Department $department, User $user): void
    {
        $this->assertManualChangeAllowed($department, $user);

        foreach ($this->assignments->findActiveByDepartment($department) as $assignment) {
            if ($assignment->getUser()->getId() === $user->getId()) {
                $this->em->remove($assignment);
            }
        }
        $this->em->flush();

        $this->audit->log(AuditEvents::ACCESS_CONTROL, AuditEvents::REVOKE, [
            'resourceType' => 'Department',
            'resourceId' => $department->getId(),
            'details' => ['removed' => $user->getId()],
        ]);
    }

    private function assertManualChangeAllowed(Department $department, User $user): void
    {
        if ($user->isSsoManaged() && $this->requestLinks->isSsoManaged($department)) {
            throw new SsoManagedDepartmentChangeException();
        }
    }
}
