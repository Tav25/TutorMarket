<?php
/**
 * Plugin Name: MarleVox Core
 * Description: Functional core of MarleVox.
 * Version: 0.22.2
 * Requires at least: 6.6
 * Requires PHP: 8.3
 * Text Domain: tutor-core-system
 */
namespace TutorMarket;
defined('ABSPATH') || exit;
const VERSION = '0.22.2';
const FILE = __FILE__;
require_once __DIR__ . '/includes/Database.php';
require_once __DIR__ . '/includes/Finance.php';
require_once __DIR__ . '/includes/CurrencyMigration.php';
require_once __DIR__ . '/includes/LegacyImport.php';
require_once __DIR__ . '/includes/Calendar.php';
require_once __DIR__ . '/includes/Packages.php';
require_once __DIR__ . '/includes/Planner.php';
require_once __DIR__ . '/includes/Auth.php';
require_once __DIR__ . '/includes/LocalPerformance.php';
require_once __DIR__ . '/includes/TutorPhotos.php';
require_once __DIR__ . '/includes/LanguageProfiles.php';
require_once __DIR__ . '/includes/Profiles.php';
require_once __DIR__ . '/includes/Wallet.php';
require_once __DIR__ . '/includes/Ratings.php';
require_once __DIR__ . '/includes/Schedule.php';
require_once __DIR__ . '/includes/TutorLessons.php';
require_once __DIR__ . '/includes/Disputes.php';
require_once __DIR__ . '/includes/AdminHistory.php';
require_once __DIR__ . '/includes/AdminTeaching.php';
require_once __DIR__ . '/includes/AdminPanel.php';
require_once __DIR__ . '/includes/Dashboard.php';
require_once __DIR__ . '/includes/Messenger.php';
require_once __DIR__ . '/includes/StudentDashboard.php';
require_once __DIR__ . '/includes/TutorDashboard.php';
require_once __DIR__ . '/includes/DemoData.php';
require_once __DIR__ . '/includes/DefenseData.php';
require_once __DIR__ . '/includes/DefenseConversation.php';
require_once __DIR__ . '/includes/Core.php';

register_activation_hook(__FILE__, [Core::class, 'activate']);
register_deactivation_hook(__FILE__, [Core::class, 'deactivate']);
add_action('plugins_loaded', [LocalPerformance::class, 'hooks']);
add_action('plugins_loaded', [Core::class, 'boot']);
