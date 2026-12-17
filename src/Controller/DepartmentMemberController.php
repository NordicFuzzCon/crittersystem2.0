<?php

namespace App\Controller;

use App\Entity\Department;
use App\Entity\DelegatedManagerRequest;
use App\Entity\User;
use App\Enum\DepartmentPosition;
use App\Exception\SsoManagedDepartmentChangeException;
use App\Repository\UserRepository;
use App\Service\DelegatedManagerService;
use App\Service\DepartmentMemberService;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Department member actions: placing members and setting their position, delegated shift-manager
 * requests/approvals, and member removal.
 *
 * An SSO-managed user's membership partially belongs to the identity provider - their position is recomputed
 * from the claimed roles on every sign-in - so the write actions here refuse them rather than make a
 * change that silently reverts on the next login. Manual changes are allowed in departments with no SSO mapping.
 */
#[IsGranted('ROLE_STAFF')]
final class DepartmentMemberController extends AbstractController
{
    public function __construct(
        private readonly DelegatedManagerService $delegated,
        private readonly DepartmentMemberService $members,
        private readonly UserRepository $users,
    ) {
    }

    #[Route('/departments/{id}/members/add', name: 'app_department_add_member', methods: ['POST'], requirements: ['id' => Requirement::UUID])]
    #[IsGranted('department:member:manage', subject: 'department')]
    public function add(#[MapEntity(mapping: ['id' => 'uuid'])] Department $department, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('addmember'.$department->getId(), (string) $request->request->get('_token'))) {
            return $this->back($department);
        }

        $user = $this->users->findOneBy(['uuid' => $request->request->getString('user')]);
        $position = DepartmentPosition::tryFrom($request->request->getString('position'));

        if (!$user instanceof User || $position === null) {
            $this->addFlash('danger', new TranslatableMessage('department.flash.pick_user_position'));
        } elseif ($user->getId() === $this->getUser()->getId() && !$this->isGranted('ROLE_ADMIN')) {
            $this->addFlash('danger', new TranslatableMessage('department.flash.cannot_change_own_position'));
        } else {
            try {
                $this->members->setPosition($department, $user, $position);
                $this->addFlash('success', new TranslatableMessage('department.flash.added', ['%name%' => $user->getName(), '%position%' => lcfirst($position->label())]));
            } catch (SsoManagedDepartmentChangeException) {
                $this->addFlash('danger', new TranslatableMessage('department.flash.sso_add'));
            }
        }

        return $this->back($department);
    }

    #[Route('/departments/{id}/members/{userId}/position', name: 'app_department_set_position', methods: ['POST'], requirements: ['id' => Requirement::UUID, 'userId' => Requirement::UUID])]
    #[IsGranted('department:member:manage', subject: 'department')]
    public function setPosition(#[MapEntity(mapping: ['id' => 'uuid'])] Department $department, #[MapEntity(mapping: ['userId' => 'uuid'])] User $userId, Request $request): Response
    {
        $position = DepartmentPosition::tryFrom($request->request->getString('position'));

        // If the user is not an admin, they cannot change their own position. This is a security measure to prevent privilege escalation.
        if ($userId->getId() === $this->getUser()->getId() && !$this->isGranted('ROLE_ADMIN')) {
            $this->addFlash('danger', new TranslatableMessage('department.flash.cannot_change_own_position'));
            return $this->back($department);
        }

        if ($this->valid($request, 'position', $department, $userId) && $position !== null) {
            try {
                $this->members->setPosition($department, $userId, $position);
                $this->addFlash('success', new TranslatableMessage('department.flash.now_position', ['%name%' => $userId->getName(), '%position%' => lcfirst($position->label())]));
            } catch (SsoManagedDepartmentChangeException) {
                $this->addFlash('danger', new TranslatableMessage('department.flash.sso_position'));
            }
        }

        return $this->back($department);
    }

    #[Route('/departments/{id}/members/{userId}/request-delegated', name: 'app_department_request_delegated', methods: ['POST'], requirements: ['id' => Requirement::UUID, 'userId' => Requirement::UUID])]
    #[IsGranted('shift:manage', subject: 'department')]
    public function requestDelegated(#[MapEntity(mapping: ['id' => 'uuid'])] Department $department, #[MapEntity(mapping: ['userId' => 'uuid'])] User $userId, Request $request): Response
    {
        if ($this->valid($request, 'reqdel', $department, $userId)) {
            $this->delegated->request($department, $userId, $this->getUser());
            $this->addFlash('success', new TranslatableMessage('department.flash.delegated_requested'));
        }

        return $this->back($department);
    }

    #[Route('/departments/{id}/members/{userId}/remove', name: 'app_department_remove_member', methods: ['POST'], requirements: ['id' => Requirement::UUID, 'userId' => Requirement::UUID])]
    #[IsGranted('department:member:manage', subject: 'department')]
    public function remove(#[MapEntity(mapping: ['id' => 'uuid'])] Department $department, #[MapEntity(mapping: ['userId' => 'uuid'])] User $userId, Request $request): Response
    {
        // If the user is not an admin, they cannot remove their own membership. This is a security measure to prevent privilege escalation.
        if ($userId->getId() === $this->getUser()->getId() && !$this->isGranted('ROLE_ADMIN')) {
            $this->addFlash('danger', new TranslatableMessage('department.flash.cannot_remove_own_membership'));
            return $this->back($department);
        }

        if ($this->valid($request, 'remove', $department, $userId)) {
            try {
                $this->members->remove($department, $userId);
                $this->addFlash('success', new TranslatableMessage('department.flash.removed', ['%name%' => $userId->getName()]));
            } catch (SsoManagedDepartmentChangeException) {
                $this->addFlash('danger', new TranslatableMessage('department.flash.sso_remove'));
            }
        }

        return $this->back($department);
    }

    #[Route('/departments/{id}/delegated/{reqId}/{decision<approve|reject>}', name: 'app_department_delegated_decide', methods: ['POST'], requirements: ['id' => Requirement::UUID, 'reqId' => Requirement::UUID])]
    #[IsGranted('delegated:approve', subject: 'department')]
    public function decide(#[MapEntity(mapping: ['id' => 'uuid'])] Department $department, #[MapEntity(mapping: ['reqId' => 'uuid'])] DelegatedManagerRequest $reqId, string $decision, Request $request): Response
    {
        // If the user is not an admin, they cannot approve or reject their own delegated request. This is a security measure to prevent privilege escalation.
        if ($reqId->getSubject()->getId() === $this->getUser()->getId() && !$this->isGranted('ROLE_ADMIN')) {
            $this->addFlash('danger', new TranslatableMessage('department.flash.cannot_decide_own_delegated_request'));
            return $this->back($department);
        }

        if ($this->isCsrfTokenValid('delegated'.$reqId->getId(), (string) $request->request->get('_token'))
            && $reqId->getDepartment()->getId() === $department->getId()) {
            if ($decision === 'approve') {
                $this->delegated->approve($reqId, $this->getUser());
            } else {
                $this->delegated->reject($reqId, $this->getUser());
            }
            $this->addFlash('success', new TranslatableMessage('department.flash.delegated_decided', ['%decision%' => $decision]));
        }

        return $this->back($department);
    }

    private function valid(Request $request, string $action, Department $department, User $user): bool
    {
        return $this->isCsrfTokenValid($action.$department->getId().'-'.$user->getId(), (string) $request->request->get('_token'));
    }

    private function back(Department $department): Response
    {
        return $this->redirectToRoute('app_department_show', ['id' => $department->getUuid()]);
    }
}
