<?php

declare(strict_types=1);

namespace Dotclear\Plugin\periodical;

use ArrayObject;
use Dotclear\App;
use Dotclear\Database\MetaRecord;
use Dotclear\Helper\Process\TraitProcess;
use Exception;

/**
 * @brief       periodical frontend class.
 * @ingroup     periodical
 *
 * @author      Jean-Christian Denis
 * @copyright   GPL-2.0 https://www.gnu.org/licenses/gpl-2.0.html
 */
class Frontend
{
    use TraitProcess;

    public static function init(): bool
    {
        return self::status(My::checkContext(My::FRONTEND));
    }

    public static function process(): bool
    {
        if (!self::status()) {
            return false;
        }

        // Tools for AI assistants connected to the blog with the plugin ClaudetteMcp
        App::behavior()->addBehavior('ClaudetteMcpAddTool', function (ArrayObject $tools): void {
            $tools->append(new ClaudetteMcp\ListPeriods());
            $tools->append(new ClaudetteMcp\SetPostPeriod());
        });

        // Nothing is published if the plugin is not enabled on this blog
        if (!My::settings()->getBool('periodical_active', false)) {
            return true;
        }

        // Periods are only updated on these pages
        if (!App::url()->isType(['default', 'feed'])) {
            return true;
        }

        App::behavior()->addBehavior('publicBeforeDocumentV2', function (): void {
            if (!App::blog()->isDefined()) {
                return;
            }

            try {
                $s = My::settings();

                Utils::lockUpdate();

                // Get periods
                $periods = App::auth()->sudo(Utils::getPeriods(...));

                // No period
                if (!($periods instanceof MetaRecord) || $periods->isEmpty()) {
                    Utils::unlockUpdate();

                    return;
                }

                $now_ts      = (int) Dater::toDate('now', 'U');
                $posts_order = $s->getStr('periodical_pub_order', false);
                if (!preg_match('/^(post_dt|post_creadt|post_id) (asc|desc)$/', $posts_order)) {
                    $posts_order = 'post_dt asc';
                }
                $cur_period = App::db()->con()->openCursor(App::db()->con()->prefix() . My::id());

                while ($periods->fetch()) {
                    // Check if period is ongoing
                    $cur_ts = (int) Dater::toDate($periods->strField('periodical_curdt'), 'U');
                    $end_ts = (int) Dater::toDate($periods->strField('periodical_enddt'), 'U');

                    if ($cur_ts < $now_ts && $now_ts < $end_ts) {
                        $max_nb  = $periods->intField('periodical_pub_nb');
                        $last_nb = 0;
                        $last_ts = $cur_ts;
                        $loop_ts = $cur_ts;
                        $limit   = 0;

                        try {
                            while (1) {
                                if ($loop_ts > $now_ts) {
                                    break;
                                }
                                $loop_ts = Dater::getNextTime($loop_ts, $periods->strField('periodical_pub_int'));
                                $limit += 1;
                            }
                        } catch (Exception) {
                        }

                        // If period need update
                        if ($limit > 0) {
                            // Get posts to publish related to this period
                            $posts_params                  = [];
                            $posts_params['periodical_id'] = $periods->intField('periodical_id');
                            $posts_params['post_status']   = App::status()->post()::PENDING;
                            $posts_params['order']         = $posts_order;
                            $posts_params['limit']         = $limit * $max_nb;
                            $posts_params['no_content']    = true;
                            $posts                         = App::auth()->sudo(Utils::getPosts(...), $posts_params);

                            if (($posts instanceof MetaRecord) && !$posts->isEmpty()) {
                                $cur_post = App::blog()->openPostCursor();

                                while ($posts->fetch()) {
                                    // Publish post with right date
                                    $cur_post->clean();
                                    $cur_post->setField('post_status', App::status()->post()::PUBLISHED);

                                    // Update post date with right date
                                    if ($s->get('periodical_upddate')) {
                                        $cur_post->setField('post_dt', Dater::toDate($last_ts, 'Y-m-d H:i:00', $posts->strField('post_tz')));
                                    } else {
                                        $cur_post->setField('post_dt', $posts->strField('post_dt'));
                                    }

                                    // Also update post url with right date
                                    if ($s->get('periodical_updurl') && is_string($cur_post->getField('post_dt'))) {
                                        $cur_post->setField('post_url', App::blog()->getPostURL(
                                            '',
                                            $cur_post->getField('post_dt'),
                                            $posts->strField('post_title'),
                                            $posts->intField('post_id')
                                        ));
                                    }

                                    $cur_post->update(
                                        'WHERE post_id = ' . $posts->intField('post_id') . ' ' .
                                        "AND blog_id = '" . App::db()->con()->escapeStr(App::blog()->id()) . "' "
                                    );

                                    // Delete post relation to this period
                                    Utils::delPost($posts->intField('post_id'));

                                    $last_nb++;

                                    // Increment upddt if nb of publishing is to the max
                                    if ($last_nb == $max_nb) {
                                        $last_ts = Dater::getNextTime($last_ts, $periods->strField('periodical_pub_int'));
                                        $last_nb = 0;
                                    }

                                    // --BEHAVIOR-- periodicalAfterPublishedPeriodicalEntry
                                    App::behavior()->callBehavior('periodicalAfterPublishedPeriodicalEntry', $posts, $periods);
                                }
                                App::blog()->triggerBlog();
                            }
                        }

                        // Update last published date of this period even if there's no post to publish
                        $cur_period->clean();
                        $cur_period->setField('periodical_curdt', Dater::toDate($loop_ts, 'Y-m-d H:i:00'));
                        $cur_period->update(
                            'WHERE periodical_id = ' . $periods->intField('periodical_id') . ' ' .
                            "AND blog_id = '" . App::db()->con()->escapeStr(App::blog()->id()) . "' "
                        );
                    }
                }
                Utils::unlockUpdate();
            } catch (Exception) {
                Utils::unlockUpdate();
            }
        });

        return true;
    }
}
