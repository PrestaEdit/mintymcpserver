<?php

declare(strict_types=1);

namespace Mintfull\MintyMcpServer\Controller\Admin;

use Mintfull\MintyMcpServer\Admin\AssetVersions;
use Mintfull\MintyMcpServer\Catalog\Images\DroppedImageStore;
use Mintfull\MintyMcpServer\Catalog\Images\ImagePreparer;
use Mintfull\MintyMcpServer\Catalog\Images\PhotoRejected;
use Mintfull\MintyMcpServer\Controller\Admin\Compat\LegacyAdminSecurity;
use Mintfull\MintyMcpServer\Controller\Admin\Compat\LegacyDemoRestricted;
use Mintfull\MintyMcpServer\Log\ModuleLogger;
use Mintfull\MintyMcpServer\Security\Capability;
use Mintfull\MintyMcpServer\Security\EmployeePermissionChecker;
use PrestaShopBundle\Security\Attribute\AdminSecurity;
use PrestaShopBundle\Security\Attribute\DemoRestricted;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Photos" tab: the photos dropped for the AI agent to put on the products, since an MCP
 * connector carries text, not files.
 *
 * Seeing the page follows the "MCP for Claude" tab permissions. Adding or deleting photos
 * also needs the permission to edit products (super administrators always have it).
 * Dropped photos belong to one shop, as the tokens do: in multistore, a single shop must be
 * selected in the back office.
 * Every URL of this controller carries the back-office _token (PrestaShop router, checked by
 * TokenizedUrlsListener); the uploads and deletions also carry a CSRF token of their own.
 */
final class PhotosAdminController extends AbstractAdminController
{
    // Before the browser shrinks them; a browser that cannot sends the photo as it is.
    public const MAX_UPLOAD_BYTES = 40 * 1024 * 1024;
    private const DOMAIN = 'Modules.Mintymcpserver.Admin';
    private const CSRF_ID = 'mintymcpserver_photos';

    private ?\Employee $employee = null;

    public function __construct(
        private readonly DroppedImageStore $store,
        private readonly ImagePreparer $preparer,
        private readonly EmployeePermissionChecker $permissionChecker,
        private readonly ModuleLogger $logger,
    ) {
    }

    /**
     * PrestaShop 8 access checks (PrestaShop 9 reads the attributes below).
     *
     * @LegacyAdminSecurity("is_granted('read', request.get('_legacy_controller'))")
     */
    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))")]
    public function indexAction(): Response
    {
        $employee = $this->currentEmployee();
        $idShop = $this->currentShopId();
        $layout = [
            'layoutTitle' => $this->trans('MCP for Claude', [], self::DOMAIN),
            'activeTab' => 'photos',
            'showSettingsTab' => $employee->isSuperAdmin(),
            'enableSidebar' => true,
            'assetVersions' => AssetVersions::forModule(AssetVersions::moduleDir()),
        ];
        if (null === $idShop) {
            return $this->render('@Modules/mintymcpserver/views/templates/admin/photos_select_shop.html.twig', $layout);
        }

        return $this->render('@Modules/mintymcpserver/views/templates/admin/photos.html.twig', $layout + [
            'canEditPhotos' => $this->canEditPhotos($employee),
            'csrfId' => self::CSRF_ID,
            'droppedImages' => [
                'images' => array_map([$this, 'present'], $this->store->page($idShop, false, 0, DroppedImageStore::MAX_PENDING)),
                'pendingCount' => $this->store->countPending($idShop),
                'maxPending' => DroppedImageStore::MAX_PENDING,
                'keepDays' => DroppedImageStore::KEEP_PENDING_DAYS,
                'maxSide' => $this->preparer->maxSide(),
                'maxUploadBytes' => self::MAX_UPLOAD_BYTES,
            ],
        ]);
    }

    /**
     * PrestaShop 8 access checks (PrestaShop 9 reads the attributes below).
     *
     * @LegacyAdminSecurity("is_granted('read', request.get('_legacy_controller'))")
     * @LegacyDemoRestricted(redirectRoute="mintymcpserver_photos")
     */
    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))")]
    #[DemoRestricted(redirectRoute: 'mintymcpserver_photos')]
    public function uploadAction(Request $request): JsonResponse
    {
        $refusal = $this->refusal($request);
        if (null !== $refusal) {
            return $refusal;
        }
        $idShop = $this->currentShopId();
        if (null === $idShop) {
            return $this->error($this->trans('Dropped photos belong to one shop. Select a shop you manage in the multistore menu at the top of the page.', [], self::DOMAIN));
        }

        $file = $request->files->get('image');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return $this->error($this->trans('The photo did not reach the server.', [], self::DOMAIN));
        }
        if ($file->getSize() > self::MAX_UPLOAD_BYTES) {
            return $this->error($this->trans('The photo is larger than %size% MB.', ['%size%' => self::MAX_UPLOAD_BYTES / 1024 / 1024], self::DOMAIN));
        }

        $employee = $this->currentEmployee();
        $name = (string) $request->request->get('name', $file->getClientOriginalName());
        try {
            $row = $this->store->add($file->getPathname(), $name, (int) $employee->id, $idShop);
        } catch (PhotoRejected $e) {
            return $this->error($this->trans($e->key, $e->parameters, self::DOMAIN));
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            $this->logger->error('Dropped photo not saved: ' . $e->getMessage(), ['file_name' => mb_substr($name, 0, 255), 'id_shop' => $idShop], (int) $employee->id);

            return $this->error($this->trans('The photo could not be saved: %error%', ['%error%' => $e->getMessage()], self::DOMAIN));
        }

        return new JsonResponse(['image' => $this->present($row)]);
    }

    /**
     * PrestaShop 8 access checks (PrestaShop 9 reads the attributes below).
     *
     * @LegacyAdminSecurity("is_granted('read', request.get('_legacy_controller'))")
     */
    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))")]
    public function previewAction(int $imageId): Response
    {
        $idShop = $this->currentShopId();
        $row = null === $idShop ? null : $this->store->get($imageId, $idShop);
        if (null === $row || !is_file($this->store->previewPath($row))) {
            throw $this->createNotFoundException();
        }
        $response = new BinaryFileResponse($this->store->previewPath($row));
        $response->headers->set('Content-Type', 'image/jpeg');
        $response->setPrivate();
        $response->setMaxAge(86400);

        return $response;
    }

    /**
     * PrestaShop 8 access checks (PrestaShop 9 reads the attributes below).
     *
     * @LegacyAdminSecurity("is_granted('read', request.get('_legacy_controller'))")
     * @LegacyDemoRestricted(redirectRoute="mintymcpserver_photos")
     */
    #[AdminSecurity("is_granted('read', request.get('_legacy_controller'))")]
    #[DemoRestricted(redirectRoute: 'mintymcpserver_photos')]
    public function deleteAction(Request $request, int $imageId): JsonResponse
    {
        $refusal = $this->refusal($request);
        if (null !== $refusal) {
            return $refusal;
        }

        $idShop = $this->currentShopId();
        if (null === $idShop || !$this->store->delete($imageId, $idShop)) {
            return $this->error($this->trans('This photo no longer exists.', [], self::DOMAIN));
        }
        $this->logger->info('Dropped photo deleted', [
            'id_dropped_image' => $imageId,
            'id_shop' => $idShop,
            'id_employee' => (int) $this->currentEmployee()->id,
        ]);

        return new JsonResponse(['deleted' => $imageId]);
    }

    /**
     * Why this upload or deletion is refused, if it is.
     */
    private function refusal(Request $request): ?JsonResponse
    {
        if (!$this->canEditPhotos($this->currentEmployee())) {
            return $this->error(
                $this->trans('Adding or deleting photos needs the permission to edit products (Catalog > Products) in your employee profile.', [], self::DOMAIN),
                Response::HTTP_FORBIDDEN
            );
        }
        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_csrf_token'))) {
            return $this->error($this->trans('Invalid security token, please try again.', [], self::DOMAIN), Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    /**
     * The photos go on products: the same right as editing a product in the back office.
     */
    private function canEditPhotos(\Employee $employee): bool
    {
        return $this->permissionChecker->isGranted($employee, Capability::PRODUCTS_UPDATE);
    }

    /**
     * A dropped photo as the page and the upload answer show it.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $id = (int) $row['id_dropped_image'];

        return [
            'id' => $id,
            'name' => (string) $row['original_name'],
            'width' => (int) $row['width'],
            'height' => (int) $row['height'],
            'kilobytes' => (int) round((int) $row['bytes'] / 1024),
            'date' => (string) $row['date_add'],
            'previewUrl' => $this->generateUrl('mintymcpserver_photos_preview', ['imageId' => $id]),
            'deleteUrl' => $this->generateUrl('mintymcpserver_photos_delete', ['imageId' => $id]),
        ];
    }

    private function error(string $message, int $status = Response::HTTP_UNPROCESSABLE_ENTITY): JsonResponse
    {
        return new JsonResponse(['error' => $message], $status);
    }

    /**
     * The shop the photos are dropped for: the one selected in the back office, the only
     * one without multistore, none in an "all shops" or group context.
     */
    private function currentShopId(): ?int
    {
        $shopContext = $this->adminShopContext();
        if ($shopContext->isSingleShopContext()) {
            $idShop = $shopContext->getId();
        } elseif (!\Shop::isFeatureActive()) {
            $idShop = (int) \Configuration::get('PS_SHOP_DEFAULT');
        } else {
            return null;
        }

        return $this->permissionChecker->canAccessShop($this->currentEmployee(), $idShop) ? $idShop : null;
    }

    private function currentEmployee(): \Employee
    {
        if (null !== $this->employee) {
            return $this->employee;
        }

        $employee = new \Employee($this->contextEmployeeId());
        if (!\Validate::isLoadedObject($employee)) {
            throw $this->createAccessDeniedException();
        }

        return $this->employee = $employee;
    }
}
