<?php
/**
 * Requirements of a TemPlaza template.
 *
 * A template package holds the template only. This class reads the list in requirements.json, looks at what
 * the site has, and fetches what is missing or too old from the update server of that extension, so it is
 * always the latest release. An extension that is new enough is never touched, and nothing is ever downgraded.
 *
 * The same file ships with every template: the template only changes requirements.json.
 *
 * @package   TemPlaza template requirements
 * @copyright Copyright (C) 2026 TemPlaza. All rights reserved.
 * @license   GNU General Public License version 2 or later; see LICENSE.txt
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Installer\Installer;
use Joomla\CMS\Installer\InstallerHelper;
use Joomla\Database\DatabaseInterface;

if (!class_exists('TzTemplateRequirements', false)) {
    class TzTemplateRequirements
    {
        public const OK       = 'ok';
        public const MISSING  = 'missing';
        public const OUTDATED = 'outdated';

        /** @var array[] */
        protected $items = [];

        /** @var string */
        protected $template = '';

        /** @var DatabaseInterface */
        protected $db;

        /** @var array  What was done in this request: element => [action, text] */
        protected $done = [];

        public function __construct(array $list)
        {
            $this->template = (string) ($list['template'] ?? '');
            $this->db       = Factory::getContainer()->get(DatabaseInterface::class);

            foreach ((array) ($list['items'] ?? []) as $item) {
                if (!empty($item['element']) && !empty($item['type'])) {
                    $this->items[] = $item + ['name' => $item['element'], 'source' => 'joomla', 'folder' => '', 'min' => '', 'level' => 'recommended', 'auto' => false, 'update' => '', 'url' => '', 'for' => '', 'after' => ''];
                }
            }
        }

        public static function fromFile(string $file): self
        {
            $list = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

            return new self(is_array($list) ? $list : []);
        }

        /**
         * The installed version of an item, '' when it is installed without a version, null when it is not installed.
         */
        public function installed(array $item): ?string
        {
            $db    = $this->db;
            $table = $item['source'] === 'tz_portfolio' ? '#__tz_portfolio_extensions' : '#__extensions';

            if ($item['source'] === 'tz_portfolio' && !in_array($db->getPrefix() . 'tz_portfolio_extensions', $db->getTableList(), true)) {
                return null;
            }

            $query = $db->getQuery(true)
                ->select($db->quoteName('manifest_cache'))
                ->from($db->quoteName($table))
                ->where($db->quoteName('type') . ' = ' . $db->quote($item['type']))
                ->where($db->quoteName('element') . ' = ' . $db->quote($item['element']));

            if ($item['folder'] !== '') {
                $query->where($db->quoteName('folder') . ' = ' . $db->quote($item['folder']));
            }

            try {
                $rows = $db->setQuery($query)->loadColumn();
            } catch (\Throwable $e) {
                return null;
            }

            if (!$rows) {
                return null;
            }

            $cache = json_decode((string) $rows[0]);

            return is_object($cache) && isset($cache->version) ? (string) $cache->version : '';
        }

        public function state(array $item): string
        {
            $version = $this->installed($item);

            if ($version === null) {
                return self::MISSING;
            }

            return $item['min'] !== '' && $version !== '' && version_compare($version, $item['min'], '<') ? self::OUTDATED : self::OK;
        }

        /**
         * Installs or updates what may be fetched without a licence key.
         *
         * @return  string[]  Names of required items that are still missing or too old. Empty: the template can be installed.
         */
        public function resolve(): array
        {
            $open  = [];
            $items = $this->items;

            // What the template cannot run without comes first: if that fails, nothing else is installed.
            usort($items, static fn ($a, $b) => ($b['level'] === 'required') <=> ($a['level'] === 'required'));

            foreach ($items as $item) {
                if ($open && $item['level'] !== 'required') {
                    break;
                }

                $state = $this->state($item);

                if ($state !== self::OK && $item['auto'] && $item['update'] !== '') {
                    $before  = $this->installed($item);
                    $release = $this->latest($item);

                    // Only ever upwards: the release must be newer than what is there, and new enough.
                    if ($release && ($before === null || $before === '' || version_compare($release['version'], $before, '>'))
                        && ($item['min'] === '' || version_compare($release['version'], $item['min'], '>='))) {
                        if ($this->install($release)) {
                            $this->done[$item['element']] = [$before === null ? 'installed' : 'updated', $release['version']];
                        } else {
                            $this->done[$item['element']] = ['failed', $release['version']];
                        }
                    } else {
                        $this->done[$item['element']] = ['unreachable', ''];
                    }

                    $state = $this->state($item);
                }

                if ($state !== self::OK && $item['level'] === 'required') {
                    $open[] = $this->line($item, $state);
                }
            }

            return $open;
        }

        /**
         * The newest stable release on an update server that fits this Joomla and this PHP.
         */
        protected function latest(array $item): ?array
        {
            if (stripos($item['update'], 'https://') !== 0) {
                return null;
            }

            try {
                $response = HttpFactory::getHttp()->get($item['update'], [], 15);
                $xml      = $response->code === 200 ? @simplexml_load_string((string) $response->body) : false;
            } catch (\Throwable $e) {
                $xml = false;
            }

            if (!$xml) {
                return null;
            }

            $best = null;

            foreach ($xml->update as $update) {
                $version = trim((string) $update->version);
                $url     = trim((string) ($update->downloads->downloadurl ?? ''));
                $php     = trim((string) $update->php_minimum);
                $target  = (string) ($update->targetplatform['version'] ?? '');
                $tags    = [];

                foreach ($update->tags->tag ?? [] as $tag) {
                    $tags[] = strtolower(trim((string) $tag));
                }

                if ($version === '' || stripos($url, 'https://') !== 0
                    || trim((string) $update->element) !== $item['element']
                    || ($tags && !in_array('stable', $tags, true))
                    || ($php !== '' && version_compare(PHP_VERSION, $php, '<'))
                    || ($target !== '' && !@preg_match('/^' . str_replace('/', '\/', $target) . '/', JVERSION))) {
                    continue;
                }

                if (!$best || version_compare($version, $best['version'], '>')) {
                    $best = ['version' => $version, 'url' => $url, 'sha256' => strtolower(trim((string) $update->sha256))];
                }
            }

            return $best;
        }

        protected function install(array $release): bool
        {
            $package = null;

            try {
                $file = InstallerHelper::downloadPackage($release['url']);

                if (!$file) {
                    return false;
                }

                $path = Factory::getApplication()->get('tmp_path') . '/' . $file;

                if ($release['sha256'] !== '' && !hash_equals($release['sha256'], (string) hash_file('sha256', $path))) {
                    @unlink($path);

                    return false;
                }

                $package = InstallerHelper::unpack($path, true);

                if (!$package || empty($package['dir'])) {
                    return false;
                }

                // An installer of its own: the one that installs the template is in the middle of its work.
                $installer = new Installer();
                $installer->setDatabase($this->db);

                return (bool) $installer->install($package['dir']);
            } catch (\Throwable $e) {
                return false;
            } finally {
                if ($package) {
                    InstallerHelper::cleanupInstall($package['packagefile'] ?? '', $package['extractdir'] ?? '');
                }
            }
        }

        protected function line(array $item, string $state): string
        {
            $text = $item['name'] . ($item['min'] !== '' ? ' ' . $item['min'] . ' or newer' : '');

            if ($state === self::OUTDATED) {
                $text .= ' (this site has ' . $this->installed($item) . ')';
            }

            return $text;
        }

        /**
         * Message for a template that cannot be installed.
         */
        public function refusal(array $open): string
        {
            $e    = static fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
            $html = '<p><strong>' . $e($this->template ?: 'This template') . ' was not installed.</strong> It needs ' . $e(implode(', ', $open))
                . ', and the site could not download it by itself.</p><ul>';

            foreach ($this->items as $item) {
                if ($item['level'] === 'required' && $this->state($item) !== self::OK && stripos($item['url'], 'https://') === 0) {
                    $html .= '<li>Install ' . $e($item['name']) . ' from <a href="' . $e($item['url']) . '" target="_blank" rel="noopener">' . $e($item['url']) . '</a>, then install the template again.</li>';
                }
            }

            return $html . '</ul>';
        }

        /**
         * The list that is shown after the template has been installed.
         */
        public function report(): string
        {
            if (!$this->items) {
                return '';
            }

            $e    = static fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
            $rows = '';

            foreach ($this->items as $item) {
                $state   = $this->state($item);
                $version = (string) $this->installed($item);
                [$action, $to] = $this->done[$item['element']] ?? ['', ''];

                if ($state === self::OK) {
                    $badge = ['success', $action === 'installed' ? 'Installed now' : ($action === 'updated' ? 'Updated now' : 'Ready')];
                    $note  = ($version !== '' ? 'Version ' . $version . '. ' : '') . (($action === 'installed' || $action === 'updated') ? $item['after'] : '');
                } else {
                    $badge = $item['level'] === 'required' ? ['danger', 'Needed'] : ['warning', $state === self::OUTDATED ? 'Update it' : 'Not installed'];
                    $note  = ($state === self::OUTDATED ? 'This site has ' . $version . ', the template was made for ' . $item['min'] . ' or newer. ' : '')
                        . ($action === 'failed' || $action === 'unreachable' ? 'The site could not download it by itself. ' : '') . $item['for'];
                }

                $link  = $state !== self::OK && stripos($item['url'], 'https://') === 0 ? ' <a href="' . $e($item['url']) . '" target="_blank" rel="noopener" style="white-space:nowrap">Get it</a>' : '';
                $rows .= '<tr><th scope="row" style="white-space:nowrap">' . $e($item['name']) . '</th><td><span class="badge bg-' . $badge[0] . '">' . $e($badge[1]) . '</span></td><td>' . $e(trim($note)) . $link . '</td></tr>';
            }

            return '<div class="card my-3" style="max-width:60rem;text-align:start"><div class="card-body"><h3 class="h5">' . $e($this->template ?: 'The template') . ' and what it works with</h3>'
                . '<table class="table table-sm align-middle mb-0"><tbody>' . $rows . '</tbody></table></div></div>';
        }
    }
}
