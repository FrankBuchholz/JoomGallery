<?php
/**
 * *********************************************************************************
 *    @package    com_joomgallery                                                 **
 *    @author     JoomGallery::ProjectTeam <team@joomgalleryfriends.net>          **
 *    @copyright  2008 - 2026  JoomGallery::ProjectTeam                           **
 *    @license    GNU General Public License version 3 or later                   **
 * *********************************************************************************
 *
 * Debug layout: shows revisions, session caches and the shared guest cache.
 * Request-only caches cannot be shown here, they live only inside one request.
 * Call: /administrator/index.php?option=com_joomgallery&view=control&layout=cache
 */

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') || die;
// phpcs:enable PSR1.Files.SideEffects

use Joomgallery\Component\Joomgallery\Administrator\Helper\CacheHelper;
use Joomgallery\Component\Joomgallery\Administrator\Service\Cache\GuestCachePolicy;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;

// Maximum length (bytes) of a dump, longer dumps are truncated
$maxStringLength = 12000;

// Number of buckets in the shared guest cache, each bucket has a serialized index of entries
$bucketCount = 64;

// Maximum number of entries shown per scope in the shared guest cache
$maxGuestEntries = 200;

// Maximum length of a value that is shown inline without expanding
$inlineLength = 40;

$app = Factory::getApplication();

// Check permission and settings to see the cache inspector
if(!CacheHelper::canShowInspector())
// Simplified check, if you just use this file but no other changes
//if(!$app->getIdentity()->authorise('core.admin', 'com_joomgallery'))
{
  throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
}

/**
 * Escape a value for HTML output
 */
$e = static function ($value): string {
  return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

/**
 * Render a cached value inline if short, otherwise as a collapsible, truncated dump
 */
$dump = static function ($value) use ($e, $maxStringLength, $inlineLength): string {
  // Normalise stdClass objects to arrays, so print_r looks the same everywhere
  if(\is_object($value) || \is_array($value))
  {
    $value = json_decode(json_encode($value), true) ?? $value;
  }

  if(\is_array($value))
  {
    $flat = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $flat = ($flat === false) ? '(not encodable)' : $flat;
    $text = print_r($value, true);
  }
  else
  {
    $flat = match(true)
    {
      $value === true  => 'true',
      $value === false => 'false',
      $value === null  => 'null',
      $value === ''    => '(empty string)',
      default          => (string) $value,
    };
    $text = $flat;
  }

  // Short values are shown inline
  if(mb_strlen($flat) <= $inlineLength)
  {
    return '<code>' . $e($flat) . '</code>';
  }

  // Byte-based cut that never splits a multibyte character
  if(\strlen($text) > $maxStringLength)
  {
    $text = mb_strcut($text, 0, $maxStringLength) . "\n… (truncated)";
  }

  return '<details><summary>' . $e(mb_substr($flat, 0, $inlineLength)) . '…</summary><pre class="small mb-0">' . $e($text) . '</pre></details>';
};

/**
 * Format a unix timestamp together with its remaining lifetime
 */
$when = static function ($timestamp) use ($e): string {
  if(!is_numeric($timestamp))
  {
    return '-';
  }

  $diff = (int) $timestamp - time();

  return $e(date('Y-m-d H:i:s', (int) $timestamp)) . ' <small class="text-muted">(' . ($diff >= 0 ? 'in ' . $diff . ' s' : 'expired ' . abs($diff) . ' s ago') . ')</small>';
};

// ---------------------------------------------------------------------------
// 1. Revisions from database table #__joomgallery_cache_revisions
// ---------------------------------------------------------------------------
$revisions     = [];
$revisionError = '';

try
{
  $db        = Factory::getContainer()->get(DatabaseInterface::class);
  $query     = $db->getQuery(true)
    ->select($db->quoteName(['scope', 'revision']))
    ->from($db->quoteName('#__joomgallery_cache_revisions'))
    ->order($db->quoteName('scope'));
  $revisions = $db->setQuery($query)->loadAssocList('scope', 'revision');
}
catch(\Throwable $th)
{
  $revisionError = $th->getMessage();
}

// ---------------------------------------------------------------------------
// 2. Session caches (nested tree below "com_joomgallery")
// ---------------------------------------------------------------------------
$envelopes = []; // Cache envelopes with "items" key, each envelope has a revision and a created timestamp
$other     = []; // Other session values without "items" key, e.g. the cleanup revision

// Get the session tree for com_joomgallery, it is a nested array of arrays and objects
$tree = $app->getSession()->get('com_joomgallery', []);

// Recursive function to walk the tree and collect cache envelopes and other values
$walk = static function ($node, string $path) use (&$walk, &$envelopes, &$other): void {
  // Convert objects to arrays for easier walking
  if(\is_object($node))
  {
    $node = (array) $node;
  }

  // If the node is not an array, it is a leaf value, store it and stop walking
  if(!\is_array($node))
  {
    $other[$path] = $node;

    return;
  }

  // If the node has an "items" key, it is a cache envelope, store it and stop walking
  if(isset($node['items']) && (\is_array($node['items']) || \is_object($node['items'])))
  {
    $envelopes[$path] = $node;

    return;
  }

  // Otherwise, walk the children of the node
  foreach($node as $key => $child)
  {
    $walk($child, $path . '.' . $key);
  }
};

$walk($tree, 'com_joomgallery');

// ---------------------------------------------------------------------------
// 3. Shared guest cache (same backend options as GuestCacheStorage)
// ---------------------------------------------------------------------------
$guestPolicy = GuestCachePolicy::get(); // Default: ['entries' => 4096, 'lifetime' => 3600]
$guest       = [];
$guestError  = '';

try
{
  // The guest cache is stored in a subdirectory of the tmp path
  $base = rtrim((string) $app->get('tmp_path', JPATH_ROOT . '/tmp'), '/\\') . '/joomgallery-guest-cache';
  // Store the previous value of cache_platformprefix to restore it later
  $prev = $app->get('cache_platformprefix', false);
  // Disable platform prefix, as GuestCacheBackend does
  $app->set('cache_platformprefix', false);

  try
  {
    foreach(['config', 'acl'] as $scope)
    {
      // Create a cache controller for the guest cache, using the same options as GuestCacheStorage
      $cache = Factory::getContainer()->get(CacheControllerFactoryInterface::class)
        ->createCacheController(
            'callback',
            [
              'defaultgroup' => 'com_joomgallery_guest_' . $scope,
              'cachebase'    => $base,
              'storage'      => $app->get('cache_handler', 'file') ?: 'file',
              'caching'      => true,
              'lifetime'     => 10080,
              'language'     => 'en-GB',
            ]
        )->cache;

      $guest[$scope] = [];

      // Each scope has multiple buckets, each bucket has a serialized index of entries
      for($i = 0; $i < $bucketCount; $i++)
      {
        $raw = $cache->get('index-' . $i);

        // Skip empty or invalid buckets
        if(!\is_string($raw))
        {
          continue;
        }

        // The index maps backend IDs to metadata (expires, hits)
        $index = @unserialize($raw, ['allowed_classes' => false]);

        // Skip invalid indexes
        if(!\is_array($index))
        {
          continue;
        }

        foreach($index as $id => $meta)
        {
          // Normalize the metadata to an array with 'expires' and 'hits' keys
          $meta = \is_array($meta) ? $meta : ['expires' => $meta, 'hits' => 1];

          // Fetch the stored entry by its ID and unserialize it
          $entry       = $cache->get((string) $id);
          $entry_array = \is_string($entry) ? @unserialize($entry, ['allowed_classes' => ['stdClass']]) : null;

          // Keep the raw value, so that $dump() formats it like the session values
          if(!\is_array($entry_array) || !\array_key_exists('value', $entry_array))
          {
            $display_value = '(value missing)';
          }
          else
          {
            $display_value = $entry_array['value'];

            // Unwrap the inner cache envelope ['value' => ..., 'expires' => ...]
            if(\is_array($display_value) && \array_key_exists('value', $display_value) && \array_key_exists('expires', $display_value))
            {
              $display_value = $display_value['value'];
            }
          }

          // Logical key
          // Typical examples:
          //   ACL: 0:edit:com_joomgallery.category:5:0:0 (User, Action, Asset, pk, Parent, use_parent)
          //   Config: Config:com_joomgallery.category:client=site:group=1:id=5:own=1:menu=101
          // Only available for entries written after this change in GuestCacheStorage::put():
          //   $cache->store(serialize(['expires' => $expires, 'value' => $value, 'namespace' => $namespace, 'key' => $key]), $id)
          $logical_key = (\is_array($entry_array) && isset($entry_array['key'])) ? (string) $entry_array['key'] : null;

          // Config keys are base64 encoded store IDs
          if($logical_key !== null && $scope === 'config')
          {
            $decoded = base64_decode($logical_key, true);

            if($decoded !== false && preg_match('/^[\x20-\x7e]+$/', $decoded))
            {
              $logical_key = $decoded;
            }
          }

          $guest[$scope][] = [
            'bucket'    => $i,
            'id'        => (string) $id,
            'key'       => $logical_key,
            'namespace' => (\is_array($entry_array) && isset($entry_array['namespace'])) ? (string) $entry_array['namespace'] : '',
            'hits'      => (int) ($meta['hits'] ?? 1),
            'expires'   => $meta['expires'] ?? null,
            'value'     => $display_value,
          ];
        }
      }

      // Sort by expiration descending: latest expiry first, expired entries after valid ones,
      // entries without a timestamp last, ties by hit count (descending)
      usort(
          $guest[$scope],
          static function (array $a, array $b): int {
            $aExpires = is_numeric($a['expires']) ? (int) $a['expires'] : PHP_INT_MIN;
            $bExpires = is_numeric($b['expires']) ? (int) $b['expires'] : PHP_INT_MIN;

            return ($bExpires <=> $aExpires) ?: ($b['hits'] <=> $a['hits']);
          }
      );
    }
  }
  finally
  {
    // Restore the previous value of cache_platformprefix
    $app->set('cache_platformprefix', $prev);
  }
}
catch(\Throwable $th)
{
  $guestError = $th->getMessage();
}
?>

<div class="container-fluid">
  <h1>JoomGallery cache inspector</h1>

  <p>
    Caching: <strong><?php echo CacheHelper::isEnabled() ? 'enabled' : 'disabled'; ?></strong>.
    Request-only caches (JoomHelper records/creators, user config group) are not listed, they exist only during one request.
  </p>

  <h2>Revisions</h2>
  <?php if($revisionError !== '') : ?>
    <div class="alert alert-danger"><?php echo $e($revisionError); ?></div>
  <?php else : ?>
    <table class="table table-sm table-striped w-auto">
      <thead><tr><th>Scope</th><th>Revision</th></tr></thead>
      <tbody>
        <?php foreach($revisions as $scope => $revision) : ?>
          <tr><td><?php echo $e($scope); ?></td><td><?php echo $e($revision); ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>

  <h2>Session caches (current user)</h2>
  <?php if(empty($envelopes)) : ?>
    <p class="text-muted">No session cache namespaces found.</p>
  <?php endif; ?>

  <?php foreach($envelopes as $path => $envelope) : ?>
    <?php
    $items = (array) $envelope['items'];
    $usage = (array) ($envelope['usage'] ?? []);

    $expiresOf = static function ($entry): int {
      return (\is_array($entry) && isset($entry['expires']) && is_numeric($entry['expires'])) ? (int) $entry['expires'] : PHP_INT_MIN;
    };
    $hitsOf    = static function ($key) use ($usage): int {
      return \is_array($usage[$key] ?? null) ? (int) ($usage[$key]['hits'] ?? 1) : 1;
    };

    // Sort by expiration descending: latest expiry first, expired entries after valid ones,
    // entries without a timestamp last, ties by hit count (descending)
    // uasort() does not hand over keys, so sort the key list and rebuild the array
    $keys = array_keys($items);
    usort(
        $keys,
        static function ($a, $b) use ($items, $expiresOf, $hitsOf): int {
          return ($expiresOf($items[$b]) <=> $expiresOf($items[$a])) ?: ($hitsOf($b) <=> $hitsOf($a));
        }
    );

    $sorted = [];

    foreach($keys as $key)
    {
      $sorted[$key] = $items[$key];
    }

    $items = $sorted;

    // Determine the scope for revision checking: "acl" for accesscache, "config" for configcache
    $scope = strpos($path, 'accesscache') !== false ? 'acl' : 'config';
    // Check if the revision in the envelope matches the current revision for this scope
    $valid = isset($envelope['revision'], $revisions[$scope]) && (string) $envelope['revision'] === (string) $revisions[$scope];
    ?>
    <div class="card mb-3">
      <div class="card-header">
        <code><?php echo $e($path); ?></code>
        <br>
        <small>
          created: <?php echo isset($envelope['created']) ? $e(date('Y-m-d H:i:s', (int) $envelope['created'])) : '-'; ?>
          | revision: <?php echo $e($envelope['revision'] ?? '-'); ?>
          <span class="badge bg-<?php echo $valid ? 'success' : 'warning'; ?>"><?php echo $valid ? 'current' : 'outdated'; ?></span>
          | entries: <?php echo \count($items); ?>
        </small>
      </div>
      <div class="table-responsive">
        <table class="table table-sm table-striped mb-0">
          <thead><tr><th>Key</th><th>Hits</th><th>Expires</th><th>Value</th></tr></thead>
          <tbody>
            <?php foreach($items as $key => $entry) : ?>
              <?php
              $decoded = base64_decode((string) $key, true);
              $label   = ($decoded !== false && preg_match('/^[\x20-\x7e]+$/', $decoded) && strpos($path, 'configcache') !== false) ? $decoded : (string) $key;
              $expires = \is_array($entry) ? ($entry['expires'] ?? null) : null;
              $value   = (\is_array($entry) && \array_key_exists('value', $entry)) ? $entry['value'] : $entry;
              $hits    = \is_array($usage[$key] ?? null) ? ($usage[$key]['hits'] ?? 1) : 1;
              ?>
              <tr>
                <td class="text-break"><code><?php echo $e($label); ?></code></td>
                <td><?php echo (int) $hits; ?></td>
                <td><?php echo $when($expires); ?></td>
                <td><?php echo $dump($value); ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endforeach; ?>

  <?php if(!empty($other)) : ?>
    <h3>Other session values</h3>
    <table class="table table-sm w-auto">
      <?php foreach($other as $path => $value) : ?>
        <tr>
          <td><code><?php echo $e($path); ?></code></td>
          <td><?php echo $e(\is_scalar($value) ? $value : json_encode($value)); ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
  <?php endif; ?>

  <h2>Shared guest cache</h2>
  <p>
    Max. entries per scope: <strong><?php echo (int) $guestPolicy['entries']; ?></strong>,
    lifetime: <strong><?php echo (int) ($guestPolicy['lifetime'] / 60); ?> min</strong>
    (handler: <code><?php echo $e($app->get('cache_handler', 'file')); ?></code>).
  </p>

  <?php if($guestError !== '') : ?>
    <div class="alert alert-danger"><?php echo $e($guestError); ?></div>
  <?php endif; ?>

  <?php foreach($guest as $scope => $entries) : ?>
    <div class="card mb-3">
      <div class="card-header">Scope&nbsp;<strong><?php echo $e($scope); ?></strong>&nbsp;(<?php echo \count($entries); ?> entries)</div>
      <?php if(!empty($entries)) : ?>
        <div class="table-responsive">
          <table class="table table-sm table-striped mb-0">
            <thead><tr><th>Bucket</th><th>Key</th><th>Hits</th><th>Expires</th><th>Value</th></tr></thead>
            <tbody>
              <?php foreach(\array_slice($entries, 0, $maxGuestEntries) as $row) : ?>
                <tr>
                  <td><?php echo (int) $row['bucket']; ?></td>
                  <td class="text-break">
                    <?php if($row['key'] !== null) : ?>
                      <code title="<?php echo $e($row['namespace']); ?>"><?php echo $e($row['key']); ?></code>
                    <?php else : ?>
                      <code class="text-muted" title="no key stored (old entry)"><?php echo $e(substr($row['id'], 0, 16)); ?>…</code>
                    <?php endif; ?>
                  </td>
                  <td><?php echo (int) $row['hits']; ?></td>
                  <td><?php echo $when($row['expires']); ?></td>
                  <td><?php echo $dump($row['value']); ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>