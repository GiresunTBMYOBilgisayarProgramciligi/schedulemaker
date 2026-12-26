<?php
/**
 * @var User $currentUser
 */

use App\Models\User;
use function App\Helpers\e;
?>
<!--begin::Header-->
<nav class="app-header navbar navbar-expand bg-body">
    <!--begin::Container-->
    <div class="container-fluid">
        <!--begin::Start Navbar Links-->
        <ul class="navbar-nav">
            <li class="nav-item">
                <a class="nav-link" data-lte-toggle="sidebar" href="#" role="button">
                    <i class="bi bi-list"></i>
                </a>
            </li>
        </ul>
        <!--end::Start Navbar Links-->
        <!--begin::End Navbar Links-->
        <ul class="navbar-nav ms-auto">
            <?php if (isset($notification_bell)): ?>
            <!--begin::Notifications-->
            <li class="nav-item dropdown" id="notification-bell" data-user-id="<?= (int)$currentUser->id ?>" data-public-key="<?= e($notification_bell['public_key']) ?>">
                <a class="nav-link" href="/admin/notifications" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Bildirimler">
                    <i class="bi bi-bell-fill"></i>
                    <span class="navbar-badge badge text-bg-danger <?= $notification_bell['unread'] ? '' : 'd-none' ?>" id="notification-count"><?= $notification_bell['unread'] ?></span>
                </a>
                <div class="dropdown-menu dropdown-menu-lg dropdown-menu-end">
                    <div class="d-flex justify-content-between align-items-center px-3 py-2">
                        <strong>Bildirimler</strong>
                        <button type="button" class="btn btn-sm btn-link p-0" data-notifications-read>Tümünü okundu işaretle</button>
                    </div>
                    <div class="dropdown-divider m-0"></div>
                    <div id="notification-list" class="overflow-auto" style="max-height: 60vh"></div>
                    <div class="dropdown-divider m-0"></div>
                    <a href="/admin/notifications" class="dropdown-item dropdown-footer">Tüm bildirimler</a>
                </div>
            </li>
            <!--end::Notifications-->
            <?php endif; ?>
            <!--begin::Fullscreen Toggle-->
            <li class="nav-item">
                <a class="nav-link" href="#" data-lte-toggle="fullscreen">
                    <i data-lte-icon="maximize" class="bi bi-arrows-fullscreen"></i>
                    <i data-lte-icon="minimize" class="bi bi-fullscreen-exit" style="display: none"></i>
                </a>
            </li>
            <!--end::Fullscreen Toggle-->
            <!--begin::Color Mode Toggle-->
            <li class="nav-item dropdown">
              <a
                class="nav-link"
                href="#"
                id="bd-theme"
                aria-label="Toggle color scheme"
                data-bs-toggle="dropdown"
                aria-expanded="false"
              >
                <i class="bi bi-sun-fill" data-lte-theme-icon="light"></i>
                <i class="bi bi-moon-fill d-none" data-lte-theme-icon="dark"></i>
                <i class="bi bi-circle-half d-none" data-lte-theme-icon="auto"></i>
              </a>
              <ul
                class="dropdown-menu dropdown-menu-end"
                aria-labelledby="bd-theme"
                style="--bs-dropdown-min-width: 8rem"
              >
                <li>
                  <button
                    type="button"
                    class="dropdown-item d-flex align-items-center"
                    data-bs-theme-value="light"
                    aria-pressed="false"
                  >
                    <i class="bi bi-sun-fill me-2"></i>
                    Light
                    <i class="bi bi-check-lg ms-auto d-none"></i>
                  </button>
                </li>
                <li>
                  <button
                    type="button"
                    class="dropdown-item d-flex align-items-center"
                    data-bs-theme-value="dark"
                    aria-pressed="false"
                  >
                    <i class="bi bi-moon-fill me-2"></i>
                    Dark
                    <i class="bi bi-check-lg ms-auto d-none"></i>
                  </button>
                </li>
                <li>
                  <button
                    type="button"
                    class="dropdown-item d-flex align-items-center"
                    data-bs-theme-value="auto"
                    aria-pressed="false"
                  >
                    <i class="bi bi-circle-half me-2"></i>
                    Auto
                    <i class="bi bi-check-lg ms-auto d-none"></i>
                  </button>
                </li>
              </ul>
            </li>
            <!--end::Color Mode Toggle-->
            <!--begin::User Menu Dropdown-->
            <li class="nav-item dropdown user-menu">
                <a href="#" class="nav-link dropdown-toggle" data-bs-toggle="dropdown">
                    <img
                            src="<?= e($currentUser->getGravatarURL(50)) ?>"
                            class="user-image rounded-circle shadow"
                            alt="User Image"
                    />
                    <span class="d-none d-md-inline"><?= e($currentUser->getFullName()) ?></span>
                </a>
                <ul class="dropdown-menu dropdown-menu-lg dropdown-menu-end">
                    <!--begin::User Image-->
                    <li class="user-header text-bg-primary">
                        <img
                                src="<?= e($currentUser->getGravatarURL(90)) ?>"
                                class="rounded-circle shadow"
                                alt="User Image"
                        />
                        <p>
                            <?= e($currentUser->getFullName()) ?>
                            <small><?= e($currentUser->getLastLogin()) ?></small>
                        </p>
                    </li>
                    <!--end::User Image-->
                    <!--begin::Menu Footer-->
                    <li class="user-footer">
                        <a href="/admin/profile" class="btn btn-light btn-flat">Profil</a>
                        <a href="/auth/logout" class="btn btn-light btn-flat float-end">Çıkış Yap</a>
                    </li>
                    <!--end::Menu Footer-->
                </ul>
            </li>
            <!--end::User Menu Dropdown-->
        </ul>
        <!--end::End Navbar Links-->
    </div>
    <!--end::Container-->
</nav>
<!--end::Header-->