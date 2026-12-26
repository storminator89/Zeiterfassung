<?php

namespace App\Http;

use LogicException;

/** Reviewed local files. The application never reads a manifest from the web root. */
final class PublicAssets
{
    public const string TABLER = 'assets/vendor/tabler/1.8.6/tabler.min.css';
    public const string ICONS = 'assets/vendor/tabler-icons/3.62.0/icons.svg';
    public const string CHART = 'assets/vendor/chartjs/4.6.4/chart.umd.min.js';
    public const string CALENDAR = 'vendor/fullcalendar/7.2.0/';

    private const array WEB = [
        'assets/brand/app-icon-512.png' => 'c860fb7440e3aa1cc127dc7e7232cd410756c8b33823e8b52f08d903f0f89427',
        'assets/brand/app-icon-192.png' => '173a9b1c0636d7b7aa283c3977d41d5d8875fbca89c0c8ea6b0809f1ed57591e',
        'assets/brand/apple-touch-icon.png' => 'e4432a4ee447042bdcee9bc42d6b07383ca4415d598577aa9d955a02c406103c',
        'assets/brand/favicon-32.png' => '542bc3d1e4154505a6546060028323d71af6e7a2354f6117ae87a0fc912dd3cd',
        'assets/brand/favicon-16.png' => '1d5b0a1451ba667844ad1f1600e252ac4cbd15413c4124bbf880a53148d573aa',
        'favicon.ico' => 'abd9b750aadd72ccddde4604798bf2901b2fd3d0d42eed97da50dfa2d1020e4c',
        'site.webmanifest' => '7b597400d2cd9faec67c5a462c3119ef566bc0edc0d281151c3289477593f68f',
        'assets/kolibri_icon.png' => '173a9b1c0636d7b7aa283c3977d41d5d8875fbca89c0c8ea6b0809f1ed57591e',
        'assets/css/main.css' => 'd293dcf9d31e0adfc0c6cda1c2f03f4c57afe325c79e223794460dc9f94c4e6f',
        'assets/css/tokens.css' => 'd4a0b55858679a731daec994141a8c11b5567ec6266432b04c653d5a71c631b2',
        'assets/css/base.css' => 'b1af34b2cddc43ec320d7c664c2e94a529057cbab0654e09d8784ccaf4ba3b5d',
        self::TABLER => 'cff61f9ab4757ffdaa68a7969c7a44141bd038338c4635eb07c972fc302328bc',
        self::ICONS => 'c06b94fe646c16279301bd0c34644d406db8469cc9b9dfa2bb403b009956c7a6',
        'assets/illustrations/calendar-plan.png' => '6bf044fd0d3ce2fa6c4f85fb4b851cfb64e7df251f8e0b3f22682b2e68b03734',
        'assets/illustrations/system-access.png' => '5bdfc67370aa4fb5f1b589d70092c90afcc2411971ad475febc806b757aef9ff',
        'assets/illustrations/focus-work.png' => '39e221e534fe0e33c3d8cd004b8ef9a7d9b2417a88d68bee8de1ec8da59f39bd',
        'assets/illustrations/calm-break.png' => '55ec1d2b0307cf7a2587c1e162e37b1f3c0ab66bbf50e5e4087263a2198af0cc',
        'assets/illustrations/day-complete.png' => '0e821f4737369e065888be366afe078ae1497d758770a466d05768a9deee78a9',
        'assets/illustrations/time-ledger.png' => '823f82d2b2c4640c3f3627c758ba834378712ce3990a65577d085df8c3162fab',
        'assets/illustrations/ui-leave.webp' => '281963cd4b694240a0c70ac3b5f017d10fa97d92554ca3a741f8c3233be784bd',
        'assets/illustrations/ui-review.webp' => 'f0f49cd33be5db10a1c742ebc7dbd3ed84ea7c7e74b55aa697a4f49353775f4e',
        'assets/illustrations/ui-settings.webp' => '01e9317341accf29f1952ae42b3db8514cde0664f510f2c931341f7cc86704e2',
        'assets/illustrations/ui-team.webp' => '2c53afac8694abc1498b86c03151dedda604ff8815ae2d7773e67e4a7bbaccda',
        'assets/illustrations/ui-terminal.webp' => '99a060638a58cd75970cdd3c6b7d1ee57e437b2e4bedc749c244e896817320a8',
        'assets/illustrations/ui-time.webp' => 'cb620763d7cd71544530ac2a77bb6ebbac617ffcb06e17a24016fe9097a3aa44',
        'assets/illustrations/ui-booking-edit.webp' => '07990296326df05639bc84bba1f8031beefbca9e9e5b00203802bc65484ef479',
        'assets/illustrations/ui-history-empty.webp' => 'd6682787c9da6f84a01dfe461c1e9b5380333fcd7aa4a457f329e9b3fa288e34',
        'assets/illustrations/ui-leave-request.webp' => 'd30a3c084c87dbd89a7fc35b47d6e0cd9eef18406211d240fd96304693d0e560',
        'assets/illustrations/ui-requests-empty.webp' => 'd1dea24bcdbcc5314ab8a9256d09a2be906c16e2d1222431fc22776edfdc4995',
        'assets/illustrations/scene-clock.webp' => '4062dfcada732e055a82979862195fd3c9b2d9d3ceb6f5ea979d49f064c62a1f',
        'assets/illustrations/scene-contactless.webp' => '12f982a5b7cb51e22fbeaf7b6dbd511ab6e0ef8e1a4311ea5da0e599c1a621bc',
        'assets/illustrations/scene-planning.webp' => '83673780b481145026dac92c0575e9364243861c104828b8ee4526343cbaa2d1',
        'assets/illustrations/scene-sign-in.webp' => 'da53c617fe28a96f6a8605230da6e8f029b75e7e27c2b962fd242c54b1a1376f',
        'assets/css/terminal_ui.css' => 'd8d79947b8a97c50ccd1d3f37d1c97a3ad626f0f92c245875b67780a2cf1f26f',
        'assets/css/vacation_ui.css' => '31d7877c68c2d884a98c9baa179199efda475895b161a556274bde3668bfce5c',
        'assets/css/supervisor_ui.css' => '50d4583d2ff2661007d1b8eba493ea2f62b3e1dd82bf7563735dccc03c057ff5',
        'assets/css/app_ui.css' => 'dcc0b25818cb250618edf6a29899ee0857311e9e712d34857060680604ead18f',
        'assets/css/chrono-records.css' => '1d8a1ab9e345e6e1e7d5635f7159d57b1358853bd50d95ee0e6120d5e67a4c4e',
        'assets/js/chrono-calendar.js' => '8260f7ac15f89c16458a644c9d1468b5f10096bf47bf6d336fb88cf9266e6323',
        'assets/icons/select-chevron.svg' => '50b039d536174290b67ac1265ec290596da0deab8d6a2038403496dfb7873b11',
        'assets/css/chrono-workspace.css' => '81bb7a6b315e94176e6d8ae2c203f52a325dc03c174f09354622623e2c673160',
        'assets/css/chrono-date-fields.css' => 'bfc0803f107613d360fb9f3427f6ec95b786acc586a41715b60ade644c236820',
        'assets/js/chrono-date-fields.js' => 'ef208ae9aa66bfd9004e47bd7455b117ab8d3d9d4d7600562feb949480f44eb7',
        'assets/js/main.js' => '003d858a697325f8497a4e7fceed88ec7eb6863802475cb3ddd351c46fc46fa1',
        'assets/js/chrono-admin.js' => '11978829351b33deab4d880800947aea372724b443db14cdba633460e17711bb',
        'assets/js/chrono-admin-users.js' => 'bb48fc422deef18006ccf5b4df6918ceda5ef92d997650f5bd465375bc87a1c0',
        'assets/js/chrono-navigation.js' => 'de18d7eb27c0af41f6029e12becb36509938a82fd4e2c688859a8b9abc242106',
        'assets/js/attendance.js' => 'c57a940f2f29e8fa041aa3b2c42d42d31d018e200b7e67e2e02b78c28ce292c2',
        'assets/js/chrono-local-web.js' => '7c2d604dbb88920f6d9c6f1b0307bbb368b6e703d2b5d64b5831865c37ead831',
    ];

    private const array SUPERVISOR = [
        self::CHART => '372b48e7d4d88925b6209150e6089664f6fa8665bddf265d9996498c4d9f1f2f',
        'assets/vendor/chartjs/4.6.4/provenance.json' => '43b3cb06e8f81824b61c9b0992e5bfe1e02cf427c546c7e17ae46e0e7da9dcb2',
        'assets/vendor/chartjs/4.6.4/LICENSE.md' => '41a84aa2caba645f966a18d9c2056b73e6d3a81d80bc0046bc0011a2634d4cce',
        'assets/vendor/chartjs/4.6.4/LICENSE-kurkle-color.md' => '89ba0032731489153d552db918b727feb05128cf9eca20092875a9ad14147671',
    ];

    private const array DASHBOARD = [
        self::CALENDAR.'LICENSE.md' => '000882c713ee4c9729c7eeafbebb04a98a633517c2e95f1258fc488853124df3',
        self::CALENDAR.'all/global.js' => 'aa5f9e0dbe4ff296f4ac4d0b58b7cc36385a6d62acd1d34e6336e4e69d63abb6',
        self::CALENDAR.'licenses/Apache-2.0.txt' => 'cfc7749b96f63bd31c3c42b5c471bf756814053e847c10f3eb003417bc523d30',
        self::CALENDAR.'licenses/preact-LICENSE' => '1fe6958409c8c257a70c587a18b6f7f412b179b456630790d30b2ec9a8e4b7d4',
        self::CALENDAR.'licenses/temporal-polyfill-LICENSE' => 'c29814b29591d08896b63870ffdd652785f5b2e3f902860645f00871b596068d',
        self::CALENDAR.'licenses/temporal-spec-LICENSE' => 'fea66f1be8df22727cd9750a85865270949107151b6414986c23ebe1929f66b3',
        self::CALENDAR.'licenses/temporal-utils-LICENSE' => 'c29814b29591d08896b63870ffdd652785f5b2e3f902860645f00871b596068d',
        self::CALENDAR.'locales/de/global.js' => 'bd83b03d856d4c29ea8451cb2d09b800097797b80965c0dfef52738709e9976a',
        self::CALENDAR.'locales/zh-tw/global.js' => 'f758ac986d8c0f7354183be01c4aae386cba337193d6787fcd0e610e53a4e3f7',
        self::CALENDAR.'provenance.json' => 'ffb291fdb1cc969ccdbe4a04d8a616188099f0ab82bed6aca62d588660027c24',
        self::CALENDAR.'skeleton.css' => '11ccdbeabb02f09b032116d558e5e128cfe36aa0640eebce306a6f0a0438e3e7',
        self::CALENDAR.'themes/classic/global.js' => '3de84db0d88807a691b480c42d92c0a7e9e26be7aa64e972dac714bdc8f6dbae',
        self::CALENDAR.'themes/classic/palette.css' => '485b3f677b1d6a757b5a1ac68c546c5beaac9d0d23a85dbf87a980d34d3fe8da',
        self::CALENDAR.'themes/classic/theme.css' => '054411844c6a9b10098aaa54213b74c05dc4f81fc718c88a9a26ae37d3a91211',
    ];

    public static function requireWeb(string $public): void
    {
        self::verify($public, self::WEB, 'Web');
    }

    public static function requireSupervisor(string $public): void
    {
        self::verify($public, self::SUPERVISOR, 'Supervisor chart');
    }

    public static function requireDashboard(string $public): void
    {
        $script = 'assets/js/chrono-calendar.js';
        self::verify($public, self::DASHBOARD + [$script => self::WEB[$script]], 'Dashboard calendar');
    }

    /** Use the reviewed digest as a cache key without re-reading files when rendering Blade. */
    public static function versioned(string $path): string
    {
        $hash = self::WEB[$path] ?? throw new LogicException('Unknown local asset.');

        return $path.'?v='.substr($hash, 0, 12);
    }

    /** @return list<string> Exact, relative filenames for the local fixture router. */
    public static function paths(): array
    {
        return array_keys(self::WEB + self::SUPERVISOR + self::DASHBOARD);
    }

    /** @param array<string, string> $files */
    private static function verify(string $public, array $files, string $area): void
    {
        foreach ($files as $name => $hash) {
            $path = $public.'/'.$name;
            if (is_link($path) || ! is_file($path) || ! is_readable($path)
                || ! hash_equals($hash, hash_file('sha256', $path) ?: '')) {
                throw new LogicException("Pinned local {$area} assets are not admitted.");
            }
        }
    }
}
