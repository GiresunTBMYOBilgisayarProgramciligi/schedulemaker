<?php

namespace App\Core;

/**
 * Genişletilmiş Asset yönetimi için yardımcı sınıf
 */
class AssetManager
{
    /**
     * @var array CSS dosyaları ve özellikleri
     * [
     *    [
     *      'path' => string,
     *      'attributes' => ['attr' => 'value']
     *    ]
     * ]
     */
    private array $css = [];

    /**
     * @var array JavaScript dosyaları ve özellikleri
     * [
     *    [
     *      'path' => string,
     *      'attributes' => ['attr' => 'value']
     *    ]
     * ]
     */
    private array $js = [];

    // Genel olarak her sayfada kullanılacak dosyalar
    private array $globalCss = [
        [//Fonts
            'path' => 'https://cdn.jsdelivr.net/npm/@fontsource/source-sans-3@5.0.12/index.css',
            'attributes' => [
                'integrity' => 'sha256-tXJfXfp6Ewt1ilPzLDtQnJV4hclT9XuaZUKyUvmyr+Q=',
                'crossorigin' => 'anonymous'
            ]
        ],
        [ //Third Party Plugin(OverlayScrollbars)
            'path' => '/assets/node_modules/overlayscrollbars/styles/overlayscrollbars.min.css',
        ],
        [//Third Party Plugin(Bootstrap Icons)
            'path' => '/assets/node_modules/bootstrap-icons/font/bootstrap-icons.min.css'
        ],
        [//Required Plugin(AdminLTE)
            'path' => '/assets/node_modules/admin-lte/dist/css/adminlte.min.css'
        ]
    ];

    private array $globalJs = [
        [//Third Party Plugin(OverlayScrollbars)
            'path' => '/assets/node_modules/overlayscrollbars/browser/overlayscrollbars.browser.es6.min.js'
        ],
        [//Required Plugin(popperjs for Bootstrap 5)
            'path' => '/assets/node_modules/@popperjs/core/dist/umd/popper.min.js'
        ],
        [
            'path' => '/assets/node_modules/bootstrap/dist/js/bootstrap.min.js'
        ],
        [
            'path' => '/assets/node_modules/admin-lte/dist/js/adminlte.min.js'
        ],
        [
            'path' => '/assets/js/gettext.php'
        ],
        [
            'path' => '/assets/js/myHTMLElements.js'
        ],
        [
            'path' => '/assets/js/csrf.js'
        ],
        [
            'path' => '/assets/js/notifications.js'
        ],
    ];

    // Sayfa özel assetleri
    private array $pageAssets = [
        /*
         * */
        'homeIndex' => [
            'js' => [
                [// Hafta navigasyonu ve mobil gün gün görünüm
                    'path' => '/assets/js/scheduleView.js'
                ],
                [
                    'path' => '/assets/js/exportSchedule.js'
                ],
                [
                    'path' => '/assets/js/programFollow.js'
                ],
                [
                    'path' => '/assets/js/getSchedule.js'
                ],
                [
                    'path' => '/assets/js/formEvents.js'
                ],
                [//Select arama işlemi için
                    'path' => '/assets/node_modules/tom-select/dist/js/tom-select.base.min.js'
                ],

            ],
            'css' => [
                [
                    'path' => "/assets/node_modules/tom-select/dist/css/tom-select.bootstrap5.min.css"
                ],
                [
                    'path' => "/assets/css/schedule.css"
                ]
            ]

        ],
        'listpages' => [
            'css' => [
                [//dataTables
                    'path' => '/assets/node_modules/datatables.net-bs5/css/dataTables.bootstrap5.min.css'
                ],
                [//dataTables Buttons
                    'path' => '/assets/node_modules/datatables.net-buttons-bs5/css/buttons.bootstrap5.min.css'
                ]
            ],
            'js' => [
                [//DataTables core
                    'path' => '/assets/node_modules/datatables.net/js/dataTables.min.js'
                ],
                [//dataTables Bootstrap 5 integration
                    'path' => '/assets/node_modules/datatables.net-bs5/js/dataTables.bootstrap5.min.js'
                ],
                [//JSZip (Excel için)
                    'path' => '/assets/node_modules/jszip/dist/jszip.min.js'
                ],
                [//pdfMake (PDF için)
                    'path' => '/assets/node_modules/pdfmake/build/pdfmake.min.js'
                ],
                [//pdfMake fonts
                    'path' => '/assets/node_modules/pdfmake/build/vfs_fonts.js'
                ],
                [//DataTables Buttons core
                    'path' => '/assets/node_modules/datatables.net-buttons/js/dataTables.buttons.min.js'
                ],
                [//DataTables Buttons Bootstrap 5 integration
                    'path' => '/assets/node_modules/datatables.net-buttons-bs5/js/buttons.bootstrap5.min.js'
                ],
                [//HTML5 export buttons
                    'path' => '/assets/node_modules/datatables.net-buttons/js/buttons.html5.min.js'
                ],
                [
                    'path' => '/assets/js/data_table.js'
                ],
                [
                    'path' => '/assets/js/ajax.js'
                ],
                [//Toplu işlemler (toolbar yoksa işlem yapmaz)
                    'path' => '/assets/js/bulkActions.js'
                ]
            ]
        ],
        'formpages' => [
            'js' => [
                [
                    'path' => '/assets/js/formEvents.js'
                ],
                [
                    'path' => '/assets/js/ajax.js'
                ],
                [//Select arama işlemi için
                    'path' => '/assets/node_modules/tom-select/dist/js/tom-select.base.min.js'
                ],
            ],
            'css' => [
                [
                    'path' => "/assets/node_modules/tom-select/dist/css/tom-select.bootstrap5.min.css"
                ]
            ]
        ],
        'importpages' => [
            'js' => [
                [
                    'path' => '/assets/js/admin/import.js'
                ]
            ],
            'css' => []
        ],
        'editschedule' => [
            'js' => [
                [// Hafta navigasyonu ve mobil gün gün görünüm
                    'path' => '/assets/js/scheduleView.js'
                ],
                [
                    'path' => '/assets/js/formEvents.js'
                ],
                [
                    'path' => '/assets/js/getSchedule.js'
                ],
                [
                    'path' => '/assets/js/admin/ScheduleCard.js'
                ],
                [
                    'path' => '/assets/js/admin/LessonScheduleCard.js'
                ],
                [
                    'path' => '/assets/js/admin/initializeScheduleCards.js'
                ],
                [//Select arama işlemi için
                    'path' => '/assets/node_modules/tom-select/dist/js/tom-select.base.min.js'
                ],
                [
                    'path' => '/assets/js/exportSchedule.js'
                ],
                [
                    'path' => '/assets/js/admin/ScheduleNotes.js'
                ],
                [
                    'path' => '/assets/js/admin/ScheduleAssistant.js'
                ],
            ],
            'css' => [
                [
                    'path' => "/assets/node_modules/tom-select/dist/css/tom-select.bootstrap5.min.css"
                ],
                [
                    'path' => "/assets/css/schedule.css"
                ],
                [
                    'path' => "/assets/css/assistant.css"
                ]
            ]
        ],
        'editexamschedule' => [
            'js' => [
                [// Hafta navigasyonu ve mobil gün gün görünüm
                    'path' => '/assets/js/scheduleView.js'
                ],
                [
                    'path' => '/assets/js/formEvents.js'
                ],
                [
                    'path' => '/assets/js/getSchedule.js'
                ],
                [
                    'path' => '/assets/js/admin/ScheduleCard.js'
                ],
                [
                    'path' => '/assets/js/admin/ExamScheduleCard.js'
                ],
                [
                    'path' => '/assets/js/admin/initializeScheduleCards.js'
                ],
                [//Select arama işlemi için
                    'path' => '/assets/node_modules/tom-select/dist/js/tom-select.base.min.js'
                ],
                [
                    'path' => '/assets/js/exportSchedule.js'
                ],
                [
                    'path' => '/assets/js/admin/ScheduleNotes.js'
                ],
                [
                    'path' => '/assets/js/admin/ScheduleAssistant.js'
                ],
            ],
            'css' => [
                [
                    'path' => "/assets/node_modules/tom-select/dist/css/tom-select.bootstrap5.min.css"
                ],
                [
                    'path' => "/assets/css/schedule.css"
                ],
                [
                    'path' => "/assets/css/assistant.css"
                ]
            ]
        ],
        'exportschedule' => [
            'js' => [
                [
                    'path' => '/assets/js/exportSchedule.js'
                ],
                [
                    'path' => '/assets/js/formEvents.js'
                ],
                [//Select arama işlemi için
                    'path' => '/assets/node_modules/tom-select/dist/js/tom-select.base.min.js'
                ],
            ],
            'css' => [
                [
                    'path' => "/assets/node_modules/tom-select/dist/css/tom-select.bootstrap5.min.css"
                ]
            ]
        ],
        'profilepage' => [
            'js' => [
                [// Hafta navigasyonu ve mobil gün gün görünüm
                    'path' => '/assets/js/scheduleView.js'
                ],
                [
                    'path' => '/assets/js/admin/ScheduleCard.js'
                ],
                [
                    'path' => '/assets/js/admin/LessonScheduleCard.js'
                ],
                [
                    'path' => '/assets/js/admin/ExamScheduleCard.js'
                ],
                [
                    'path' => '/assets/js/admin/initializeScheduleCards.js'
                ],
                [
                    'path' => '/assets/js/admin/SingleScheduleHandler.js'
                ],
                [
                    'path' => '/assets/js/exportSchedule.js'
                ],
                [
                    'path' => '/assets/js/admin/ScheduleNotes.js'
                ],
                [
                    'path' => '/assets/js/admin/AiSettings.js'
                ],
                [
                    'path' => '/assets/js/admin/NotificationSettings.js'
                ],
            ],
            'css' => [
                [
                    'path' => "/assets/css/schedule.css"
                ]
            ]
        ],
        'singlepages' => [
            'js' => [
                [// Hafta navigasyonu ve mobil gün gün görünüm
                    'path' => '/assets/js/scheduleView.js'
                ],
                [
                    'path' => '/assets/js/admin/ScheduleCard.js'
                ],
                [
                    'path' => '/assets/js/admin/LessonScheduleCard.js'
                ],
                [
                    'path' => '/assets/js/admin/ExamScheduleCard.js'
                ],
                [
                    'path' => '/assets/js/admin/initializeScheduleCards.js'
                ],
                [
                    'path' => '/assets/js/admin/SingleScheduleHandler.js'
                ],
                [
                    'path' => '/assets/js/ajax.js'
                ],
                [
                    'path' => '/assets/js/exportSchedule.js'
                ],
            ],
            'css' => [
                [
                    'path' => "/assets/css/schedule.css"
                ]
            ]
        ],
        'classroompage' => [
            'js' => [
                [// Hafta navigasyonu ve mobil gün gün görünüm
                    'path' => '/assets/js/scheduleView.js'
                ],
                [
                    'path' => '/assets/js/admin/ScheduleCard.js'
                ],
                [
                    'path' => '/assets/js/admin/LessonScheduleCard.js'
                ],
                [
                    'path' => '/assets/js/admin/ExamScheduleCard.js'
                ],
                [
                    'path' => '/assets/js/admin/initializeScheduleCards.js'
                ],
                [
                    'path' => '/assets/js/admin/SingleScheduleHandler.js'
                ],
                [
                    'path' => '/assets/js/ajax.js'
                ],
                [
                    'path' => '/assets/js/exportSchedule.js'
                ],
            ],
            'css' => [
                [
                    'path' => "/assets/css/schedule.css"
                ]
            ]
        ],
        'loginpage' => [
            'js' => [
                [
                    'path' => '/assets/js/ajax.js'
                ],
            ],
            'css' => [
            ]
        ]
    ];

    public function __construct()
    {
        // Global assetleri ekle
        $this->css = $this->globalCss;
        $this->js = $this->globalJs;
    }

    /**
     * CSS dosyası ekler
     *
     * @param string $path CSS dosya yolu
     * @param array $attributes Ek öznitelikler (integrity, crossorigin vb.)
     * @return void
     */
    public function addCss(string $path, array $attributes = []): void
    {
        // Aynı dosyanın daha önce eklenip eklenmediğini kontrol et
        foreach ($this->css as $css) {
            if ($css['path'] === $path) {
                return;
            }
        }

        $this->css[] = [
            'path' => $path,
            'attributes' => $attributes
        ];
    }

    /**
     * JavaScript dosyası ekler
     *
     * @param string $path JavaScript dosya yolu
     * @param array $attributes Ek öznitelikler (async, defer, integrity vb.)
     * @return void
     */
    public function addJs(string $path, array $attributes = []): void
    {
        // Aynı dosyanın daha önce eklenip eklenmediğini kontrol et
        foreach ($this->js as $js) {
            if ($js['path'] === $path) {
                return;
            }
        }

        $this->js[] = [
            'path' => $path,
            'attributes' => $attributes
        ];
    }

    /**
     * Sayfa için gerekli assetleri yükler
     *
     * @param string $page Sayfa adı (view dosyasının adı)
     * @return void
     */
    public function loadPageAssets(string $page): void
    {
        // Sayfa özel assetleri ekle
        if (isset($this->pageAssets[$page])) {
            if (isset($this->pageAssets[$page]['css'])) {
                foreach ($this->pageAssets[$page]['css'] as $css) {
                    $this->addCss($css['path'], $css['attributes'] ?? []);
                }
            }
            if (isset($this->pageAssets[$page]['js'])) {
                foreach ($this->pageAssets[$page]['js'] as $js) {
                    $this->addJs($js['path'], $js['attributes'] ?? []);
                }
            }
        }
    }

    /**
     * CSS linklerini render eder
     *
     * @return string HTML CSS linkleri
     */
    public function renderCss(): string
    {
        $output = '';
        foreach ($this->css as $css) {
            $attributes = '';
            // Temel öznitelikler
            $attributes .= ' rel="stylesheet"';
            $attributes .= ' href="' . self::versioned($css['path']) . '"';

            // Ek öznitelikler
            if (isset($css['attributes']) && is_array($css['attributes'])) {
                foreach ($css['attributes'] as $key => $value) {
                    $attributes .= ' ' . $key . '="' . htmlspecialchars($value) . '"';
                }
            }

            $output .= '<link' . $attributes . ' />' . PHP_EOL;
        }
        return $output;
    }

    /**
     * JavaScript scriptlerini render eder
     *
     * @return string HTML script tagları
     */
    public function renderJs(): string
    {
        $output = '';
        foreach ($this->js as $js) {
            $attributes = '';
            // Temel öznitelikler
            $attributes .= ' src="' . self::versioned($js['path']) . '"';

            // Ek öznitelikler
            if (isset($js['attributes']) && is_array($js['attributes'])) {
                foreach ($js['attributes'] as $key => $value) {
                    $attributes .= ' ' . $key . '="' . htmlspecialchars($value) . '"';
                }
            }

            $output .= '<script' . $attributes . '></script>' . PHP_EOL;
        }
        return $output;
    }

    /**
     * Yerel dosya yoluna son değiştirilme zamanına dayalı sürüm parametresi ekler.
     * Dosya değiştiğinde URL de değişir ve tarayıcı önbelleği otomatik olarak geçersiz kalır.
     * Harici (CDN) adresler ve bulunamayan dosyalar olduğu gibi bırakılır.
     *
     * @param string $path Asset yolu (ör. /assets/js/ajax.js)
     * @return string Sürüm parametreli yol
     */
    public static function versioned(string $path): string
    {
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return $path;
        }

        $file = dirname(__DIR__, 2) . '/Public' . strtok($path, '?');
        $mtime = is_file($file) ? filemtime($file) : false;
        if ($mtime === false) {
            return $path;
        }

        return $path . (str_contains($path, '?') ? '&' : '?') . 'v=' . $mtime;
    }
}
