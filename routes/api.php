<?php

use App\Contacts\AutoMails;
use App\Http\Controllers\Admin;
use App\Http\Controllers\OAuthController;
use App\Http\Controllers\PublicController;
use App\Http\Controllers\Tenant\AccountController;
use App\Http\Controllers\Tenant\AgentController;
use App\Http\Controllers\Tenant\ApprovalController;
use App\Http\Controllers\Tenant\AutomationController;
use App\Http\Controllers\Tenant\CatalogueController;
use App\Http\Controllers\Tenant\ClientController;
use App\Http\Controllers\Tenant\ConnectController;
use App\Http\Controllers\Tenant\ContactController;
use App\Http\Controllers\Tenant\DocumentController;
use App\Http\Controllers\Tenant\EnquiryController;
use App\Http\Controllers\Tenant\ExperimentController;
use App\Http\Controllers\Tenant\FileController;
use App\Http\Controllers\Tenant\GrowthController;
use App\Http\Controllers\Tenant\GuardController;
use App\Http\Controllers\Tenant\HomeController;
use App\Http\Controllers\Tenant\KeywordController;
use App\Http\Controllers\Tenant\LaunchController;
use App\Http\Controllers\Tenant\LeadController;
use App\Http\Controllers\Tenant\MailboxController;
use App\Http\Controllers\Tenant\MarketController;
use App\Http\Controllers\Tenant\MeetingController;
use App\Http\Controllers\Tenant\MoneyController;
use App\Http\Controllers\Tenant\OutlookController;
use App\Http\Controllers\Tenant\PhoneController;
use App\Http\Controllers\Tenant\PriceController;
use App\Http\Controllers\Tenant\ProblemController;
use App\Http\Controllers\Tenant\ProductController;
use App\Http\Controllers\Tenant\ProgressController;
use App\Http\Controllers\Tenant\ResearchController;
use App\Http\Controllers\Tenant\ReturningController;
use App\Http\Controllers\Tenant\SalesReportController;
use App\Http\Controllers\Tenant\SellController;
use App\Http\Controllers\Tenant\SocialController;
use App\Http\Controllers\Tenant\SplitTestController;
use App\Http\Controllers\Tenant\StudioController;
use App\Http\Controllers\Tenant\SupportController;
use App\Http\Controllers\Tenant\TryController;
use App\Http\Controllers\Tenant\WorkspaceController;
use App\Http\Controllers\TwoFactorController;
use App\Platform\Legal;
use App\Platform\Providers;
use Illuminate\Support\Facades\Route;

$twoFactor = function () {
    Route::controller(TwoFactorController::class)->prefix('two-factor')->middleware('throttle:auth')->group(function () {
        Route::post('/start', 'start');
        Route::post('/confirm', 'confirm');
        Route::post('/disable', 'disable');
    });
};

/* ---------- visitors ---------- */
Route::controller(PublicController::class)->middleware('throttle:60,1')->group(function () {
    Route::get('/site', 'site');
    Route::get('/legal/{kind}', 'legal')->whereIn('kind', Legal::KINDS);
});

/* ---------- workspace accounts ---------- */
Route::controller(AccountController::class)->group(function () {
    Route::get('/options', 'options');
    Route::get('/invitations/{token}', 'invitation')->middleware('throttle:auth');
    Route::middleware('throttle:auth')->group(function () {
        Route::post('/register', 'register');
        Route::post('/login', 'login');
        Route::post('/login/code', 'code');
        Route::post('/forgot-password', 'forgot');
        Route::post('/reset-password', 'reset');
    });
    Route::middleware('auth:web')->group(function () {
        Route::get('/me', 'me');
        Route::post('/logout', 'logout');
        Route::put('/password', 'password')->middleware('throttle:auth');
        Route::put('/profile', 'update')->middleware('throttle:auth');
        Route::post('/verify-email/again', 'resend')->middleware('throttle:3,1');
        Route::post('/invitations/{token}/accept', 'accept');
        Route::post('/agree', 'agree');
        Route::get('/devices', 'devices');
        Route::get('/phone/message', [PhoneController::class, 'message']);
        Route::post('/devices/sign-out-others', 'signOutOthers')->middleware('throttle:auth');
        Route::post('/leave/{tenant}', 'leave')->whereNumber('tenant');
        Route::delete('/account', 'destroy')->middleware('throttle:auth');
    });
});
Route::middleware('auth:web')->group($twoFactor);
Route::post('/browser-errors', [Admin\ErrorController::class, 'browser'])->middleware(['auth:web', 'throttle:10,1']);
Route::post('/workspaces', [WorkspaceController::class, 'store'])->middleware(['auth:web', 'verified']);

/* ---------- workspace ---------- */
Route::middleware(['auth:web', 'verified', 'tenant'])->whereNumber(['device', 'meeting', 'line', 'purchase', 'launch', 'scenario', 'target', 'decision', 'entry', 'idea', 'document', 'problem', 'message', 'picture', 'enquiry', 'review', 'offer', 'competitor', 'test', 'week', 'question', 'fact', 'run', 'approval', 'product', 'store', 'account', 'project', 'lead', 'icp', 'item', 'campaign', 'workflow', 'task', 'user', 'invitation', 'step', 'contact', 'client', 'experiment'])->group(function () {
    Route::controller(HomeController::class)->group(function () {
        Route::get('/home', 'index');
        Route::get('/notices', 'notices');
        Route::post('/alerts/read', 'read');
        Route::get('/news', 'news');
        Route::post('/news/{id}/read', 'readNews')->whereNumber('id');
        Route::get('/tasks', 'tasks');
        Route::post('/tasks', 'saveTask')->middleware('can.do:content.write');
        Route::patch('/tasks/{task}', 'saveTask')->middleware('can.do:content.write');
        Route::delete('/tasks/{task}', 'deleteTask')->middleware('can.do:content.write');
        Route::get('/people', 'people');
        Route::get('/analytics', 'analytics');
        Route::get('/analytics/buyers', 'buyers');
        Route::post('/analytics/report', 'report')->middleware(['can.do:content.write', 'throttle:ai']);
        Route::get('/analytics/export', 'exportReports')->middleware('can.do:data.export');
    });
    Route::controller(ProblemController::class)->middleware('feature:problems')->group(function () {
        Route::get('/health', 'health');
        Route::get('/why', 'why');
        Route::get('/problems', 'index');
        Route::middleware('can.do:content.write')->group(function () {
            Route::post('/problems/{problem}/give', 'give');
            Route::post('/problems/{problem}/solved', 'solve');
            Route::post('/problems/{problem}/ignore', 'ignore');
            Route::put('/problems/level', 'level')->middleware('can.do:workspace.manage');
        });
    });
    Route::controller(OutlookController::class)->group(function () {
        Route::middleware('feature:forecast')->group(function () {
            Route::get('/forecast', 'forecast');
            Route::get('/forecast/products', 'products');
            Route::get('/forecast/exact', 'exact');
            Route::get('/risks', 'risks');
            Route::get('/chances', 'chances');
            Route::get('/decisions', 'decisions');
            Route::get('/decisions/help', 'help');
            Route::middleware('can.do:content.write')->group(function () {
                Route::post('/decisions', 'decide');
                Route::post('/decisions/{decision}/result', 'judge');
                Route::delete('/decisions/{decision}', 'forget');
            });
        });
        Route::put('/outlook', 'settings')->middleware('can.do:workspace.manage');
        Route::middleware(['feature:money', 'can.do:workspace.manage'])->prefix('money')->group(function () {
            Route::get('/', 'money');
            Route::post('/entries', 'entry');
            Route::put('/entries/{entry}', 'entry');
            Route::delete('/entries/{entry}', 'removeEntry');
        });
        Route::middleware('feature:ideas')->prefix('ideas')->group(function () {
            Route::get('/', 'ideas');
            Route::get('/gaps', 'gaps');
            Route::middleware('can.do:content.write')->group(function () {
                Route::post('/find', 'findIdeas')->middleware('throttle:ai');
                Route::post('/', 'idea');
                Route::put('/{idea}', 'idea');
            });
        });
    });
    Route::controller(PhoneController::class)->middleware('feature:phone')->prefix('phone')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'save');
        Route::post('/{device}/test', 'test')->middleware('throttle:10,1');
        Route::delete('/{device}', 'forget');
    });
    Route::controller(MeetingController::class)->middleware(['can.do:content.write', 'feature:meetings'])->prefix('meetings')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'read')->middleware('throttle:ai');
        Route::post('/{meeting}/{line}', 'answer');
        Route::delete('/{meeting}', 'forget');
    });
    Route::controller(LaunchController::class)->middleware('can.do:content.write')->group(function () {
        Route::middleware('feature:suppliers')->prefix('suppliers')->group(function () {
            Route::get('/', 'suppliers');
            Route::put('/offers/{document}', 'terms');
            Route::post('/purchases', 'purchase');
            Route::put('/purchases/{purchase}', 'purchase');
            Route::delete('/purchases/{purchase}', 'forgetPurchase');
        });
        Route::middleware('feature:launch')->prefix('launches')->group(function () {
            Route::get('/', 'launches');
            Route::post('/', 'saveLaunch');
            Route::get('/{launch}', 'launch');
            Route::put('/{launch}', 'saveLaunch');
            Route::post('/{launch}/start', 'beginLaunch');
            Route::put('/{launch}/product', 'launched');
            Route::delete('/{launch}', 'forgetLaunch');
        });
        Route::middleware('feature:countries')->prefix('countries')->group(function () {
            Route::get('/', 'countries');
            Route::put('/{code}', 'country');
            Route::delete('/{code}', 'forgetCountry');
        });
    });
    Route::controller(DocumentController::class)->middleware(['feature:documents', 'can.do:content.write'])->prefix('documents')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store')->middleware('throttle:20,1');
        Route::get('/{document}', 'show');
        Route::put('/{document}', 'update');
        Route::post('/{document}/use', 'use');
        Route::post('/{document}/paid', 'paid');
        Route::delete('/{document}', 'destroy');
    });
    Route::controller(ProgressController::class)->prefix('progress')->group(function () {
        Route::get('/', 'show');
        Route::put('/', 'plan')->middleware('can.do:content.write');
        Route::put('/{month}', 'month')->middleware('can.do:content.write')->where('month', '\d{4}-\d{2}');
    });
    Route::controller(AgentController::class)->prefix('agent')->group(function () {
        Route::get('/', 'index');
        Route::get('/runs/{run}', 'show');
        Route::middleware('can.do:content.write')->group(function () {
            Route::post('/setup', 'setup')->middleware('throttle:ai');
            Route::post('/plan', 'plan')->middleware('throttle:ai');
            Route::post('/why', 'why')->middleware(['throttle:ai', 'feature:problems']);
            Route::post('/runs/{run}/begin', 'begin');
            Route::post('/runs/{run}/{action}', 'control')->whereIn('action', ['pause', 'resume', 'stop']);
            Route::post('/runs/{run}/steps/{step}/retry', 'retry');
        });
        Route::put('/rules', 'rules')->middleware('can.do:workspace.manage');
    });
    Route::controller(GrowthController::class)->group(function () {
        Route::get('/growth', 'index');
        Route::get('/growth/briefing', 'briefing');
        Route::put('/growth/goals', 'goals')->middleware('can.do:content.write');
        Route::get('/team', 'team');
        Route::middleware('feature:plan')->prefix('week')->group(function () {
            Route::get('/', 'week');
            Route::get('/month', 'month');
            Route::middleware('can.do:content.write')->group(function () {
                Route::post('/', 'plan')->middleware('throttle:ai');
                Route::post('/{week}/start/{step?}', 'start')->whereNumber('step');
                Route::post('/{week}/done/{step}', 'done')->whereNumber('step');
            });
        });
        Route::middleware('feature:ask')->prefix('questions')->group(function () {
            Route::get('/', 'questions');
            Route::post('/', 'ask')->middleware(['can.do:content.write', 'throttle:ai']);
            Route::post('/command', 'command')->middleware(['can.do:content.write', 'feature:voice', 'throttle:20,1']);
            Route::delete('/{question}', 'forget')->middleware('can.do:content.write');
        });
        Route::get('/knowledge', 'knowledge');
        Route::middleware('can.do:content.write')->prefix('knowledge')->group(function () {
            Route::post('/', 'saveFact');
            Route::post('/read', 'read')->middleware('throttle:ai');
            Route::put('/{fact}', 'saveFact');
            Route::delete('/{fact}', 'deleteFact');
        });
    });
    Route::controller(GuardController::class)->prefix('guard')->group(function () {
        Route::get('/', 'show');
        Route::post('/stop', 'stop')->middleware('can.do:workspace.manage');
        Route::post('/start', 'start')->middleware('can.do:workspace.manage');
    });
    Route::controller(ApprovalController::class)->prefix('approvals')->group(function () {
        Route::get('/', 'index');
        Route::middleware('can.do:approvals.review')->group(function () {
            Route::post('/all', 'all');
            Route::post('/together/{bundle}', 'together')->where('bundle', '[A-Za-z0-9]{16}');
            Route::post('/{approval}', 'decide');
            Route::post('/{approval}/retry', 'retry');
            Route::post('/{approval}/undo', 'undo');
            Route::post('/{approval}/later', 'later');
            Route::post('/{approval}/proof', 'proof')->middleware('throttle:20,1');
        });
    });
    Route::controller(MoneyController::class)->group(function () {
        Route::middleware('feature:profit')->group(function () {
            Route::get('/profit', 'profit');
            Route::get('/profit/channels', 'channels');
            Route::get('/profit/export', 'export')->middleware('can.do:data.export');
            Route::get('/what-if', 'whatIf');
        });
        Route::middleware('feature:ads')->group(function () {
            Route::get('/ads', 'ads');
            Route::get('/ads/tired', 'tired');
            Route::get('/ads/which', 'which');
            Route::put('/ads/plan', 'plan')->middleware('can.do:content.write');
            Route::post('/ads/change', 'changeAd')->middleware(['can.do:content.write', 'feature:adchange', 'throttle:20,1']);
            Route::middleware(['can.do:content.write', 'feature:adstart'])->group(function () {
                Route::get('/ads/new', 'newAd');
                Route::post('/ads/texts', 'adTexts')->middleware('throttle:ai');
                Route::post('/ads/start', 'startAd')->middleware('throttle:20,1');
            });
        });
        Route::middleware('feature:review')->prefix('product-pages')->group(function () {
            Route::get('/', 'pages');
            Route::get('/{product}', 'page');
            Route::post('/', 'reviewMany')->middleware(['can.do:content.write', 'throttle:5,1']);
            Route::post('/{product}', 'review')->middleware(['can.do:content.write', 'throttle:20,1']);
        });
    });
    Route::controller(SellController::class)->group(function () {
        Route::get('/visibility', 'visibility')->middleware('feature:visibility');
        Route::middleware('feature:stockreturns')->prefix('returns')->group(function () {
            Route::get('/', 'returns');
            Route::get('/sending', 'sending');
            Route::put('/sending', 'saveSending')->middleware('can.do:content.write');
            Route::get('/export', 'exportReturns')->middleware('can.do:data.export');
        });
        Route::middleware('feature:reviews')->prefix('reviews')->group(function () {
            Route::get('/', 'reviews');
            Route::middleware('can.do:content.write')->group(function () {
                Route::post('/sort', 'sortReviews')->middleware('throttle:ai');
                Route::post('/{review}/answer', 'answerReview')->middleware('throttle:ai');
                Route::patch('/{review}', 'saveReview');
            });
        });
        Route::middleware('feature:promotions')->prefix('offers')->group(function () {
            Route::get('/', 'offers');
            Route::get('/{offer}', 'offer');
            Route::middleware('can.do:content.write')->group(function () {
                Route::post('/', 'saveOffer');
                Route::put('/{offer}', 'saveOffer');
                Route::post('/{offer}/plan', 'planOffer');
                Route::post('/{offer}/prices', 'offerPrices')->middleware('throttle:10,1');
                Route::delete('/{offer}', 'deleteOffer');
            });
        });
    });
    Route::controller(ProductController::class)->prefix('products')->group(function () {
        Route::get('/', 'index');
        Route::get('/export', 'export')->middleware('can.do:data.export');
        Route::get('/restock', 'restock');
        Route::get('/still', 'still');
        Route::get('/{product}', 'show');
        Route::get('/{product}/connected', 'connected')->middleware(['can.do:content.write', 'feature:connected']);
        Route::put('/{product}/facts', 'facts')->middleware('can.do:content.write');
        Route::put('/{product}/tags', 'tags')->middleware('can.do:content.write');
        Route::post('/improve', 'improveMany')->middleware(['can.do:content.write', 'throttle:ai']);
        Route::post('/{product}/improve', 'improve')->middleware(['can.do:content.write', 'throttle:ai']);
    });
    Route::controller(CatalogueController::class)->prefix('catalogue')->middleware('feature:catalogue')->group(function () {
        Route::get('/', 'index');
        Route::get('/match', 'suggestions');
        Route::get('/export', 'export')->middleware('can.do:data.export');
        Route::get('/changes/export', 'exportChanges')->middleware('can.do:data.export');
        Route::middleware('can.do:content.write')->group(function () {
            Route::post('/match', 'match');
            Route::post('/change/preview', 'preview')->middleware('throttle:60,1');
            Route::post('/change', 'apply')->middleware('throttle:20,1');
            Route::post('/texts', 'writeMany')->middleware('throttle:ai');
            Route::delete('/{product}/match', 'separate');
            Route::put('/{product}/set', 'set');
            Route::post('/{product}/text', 'write')->middleware('throttle:ai');
        });
        Route::get('/{product}', 'show');
    });
    Route::controller(TryController::class)->group(function () {
        Route::middleware('feature:profit')->prefix('try')->group(function () {
            Route::get('/', 'start');
            Route::get('/count', 'count');
            Route::get('/saved', 'saved');
            Route::get('/model', 'model');
            Route::put('/model', 'checked')->middleware('can.do:workspace.manage');
            Route::middleware('can.do:content.write')->group(function () {
                Route::post('/', 'save');
                Route::post('/{scenario}/start', 'begin');
                Route::post('/{scenario}/came', 'judge');
                Route::delete('/{scenario}', 'forget');
            });
        });
        Route::middleware('feature:share')->prefix('budget')->group(function () {
            Route::get('/', 'budget');
            Route::post('/count', 'countBudget')->middleware('can.do:content.write');
            Route::post('/ask', 'askBudget')->middleware(['can.do:content.write', 'throttle:10,1']);
        });
        Route::middleware('feature:targets')->prefix('targets')->group(function () {
            Route::get('/', 'targets');
            Route::get('/{target}', 'target');
            Route::middleware('can.do:content.write')->group(function () {
                Route::post('/', 'saveTarget');
                Route::put('/{target}', 'saveTarget');
                Route::post('/{target}/start', 'startTarget');
                Route::delete('/{target}', 'forgetTarget');
            });
        });
        Route::get('/prices/{product}/places', 'places')->middleware('feature:catalogue');
        Route::post('/prices/{product}/places', 'everywhere')->middleware(['can.do:content.write', 'feature:catalogue', 'feature:prices', 'throttle:20,1']);
    });
    Route::controller(PriceController::class)->prefix('prices')->group(function () {
        Route::get('/', 'index');
        Route::put('/rules', 'rules')->middleware('can.do:content.write');
        Route::put('/costs', 'costs')->middleware('can.do:content.write');
        Route::post('/{product}', 'change')->middleware(['can.do:content.write', 'feature:prices']);
    });
    Route::controller(ConnectController::class)->prefix('connect')->group(function () {
        Route::get('/', 'index');
        Route::get('/csv/template', 'template');
        Route::middleware('can.do:stores.manage')->group(function () {
            Route::post('/csv', 'csv');
            Route::post('/typed', 'typed');
            Route::post('/woocommerce', 'woocommerce');
            Route::post('/stores/{store}/check', 'checkStore');
            Route::post('/stores/{store}/sync', 'syncStore');
            Route::delete('/stores/{store}', 'disconnectStore');
            Route::put('/channels/{account}', 'choose');
            Route::post('/channels/{account}/refresh', 'refreshChannel');
            Route::delete('/channels/{account}', 'disconnectChannel');
        });
    });
    Route::controller(MailboxController::class)->prefix('mailbox')->middleware('can.do:stores.manage')->group(function () {
        Route::post('/', 'save')->middleware('throttle:10,5');
        Route::put('/', 'change');
        Route::post('/read', 'read')->middleware('throttle:10,1');
    });
    Route::controller(SalesReportController::class)->prefix('markets')->group(function () {
        Route::get('/', 'index');
        Route::middleware(['can.do:stores.manage', 'feature:markets', 'throttle:30,1'])->group(function () {
            Route::post('/open', 'open');
            Route::post('/save', 'save');
        });
    });
    Route::post('/connect/{provider}/start', [OAuthController::class, 'start'])->whereIn('provider', Providers::SIGN_IN)->middleware('can.do:stores.manage');
    Route::get('/search-words', [KeywordController::class, 'google'])->middleware('feature:search');
    Route::controller(KeywordController::class)->prefix('keywords')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store')->middleware('can.do:content.write');
        Route::patch('/{keyword}', 'update')->middleware('can.do:content.write')->whereNumber('keyword');
    });
    Route::controller(ResearchController::class)->prefix('research')->group(function () {
        Route::get('/', 'index');
        Route::get('/{project}', 'show');
        Route::middleware('can.do:content.write')->group(function () {
            Route::post('/', 'store')->middleware('throttle:ai');
            Route::post('/{project}/again', 'again')->middleware('throttle:ai');
            Route::put('/{project}/repeat', 'repeat');
            Route::post('/{project}/task', 'task');
            Route::post('/{project}/campaign', 'campaign');
            Route::delete('/{project}', 'destroy');
        });
    });
    Route::controller(MarketController::class)->group(function () {
        Route::middleware('feature:watch')->prefix('competitors')->group(function () {
            Route::get('/', 'competitors');
            Route::middleware('can.do:content.write')->group(function () {
                Route::post('/', 'add')->middleware('throttle:20,1');
                Route::post('/look', 'look')->middleware('throttle:5,1');
                Route::delete('/{competitor}', 'remove');
            });
        });
        Route::middleware('feature:pages')->prefix('page-check')->group(function () {
            Route::get('/', 'pages');
            Route::post('/', 'check')->middleware(['can.do:content.write', 'throttle:5,1']);
        });
    });
    Route::controller(SocialController::class)->middleware('feature:social')->prefix('social')->group(function () {
        Route::get('/', 'index');
        Route::get('/posts', 'posts');
        Route::middleware('can.do:content.write')->group(function () {
            Route::post('/{message}/answer', 'answer')->middleware('throttle:ai');
            Route::post('/{message}/send', 'send');
            Route::patch('/{message}', 'update');
        });
    });
    Route::controller(EnquiryController::class)->middleware('feature:enquiries')->prefix('enquiries')->group(function () {
        Route::middleware('can.do:stores.manage')->group(function () {
            Route::post('/indiamart', 'connect')->middleware('throttle:5,5');
            Route::post('/indiamart/read', 'read')->middleware('throttle:5,1');
            Route::get('/form', 'form');
            Route::post('/form', 'newForm');
            Route::delete('/form', 'noForm');
        });
        Route::get('/', 'index');
        Route::get('/{enquiry}', 'show');
        Route::middleware('can.do:content.write')->group(function () {
            Route::post('/', 'store');
            Route::patch('/{enquiry}', 'update');
            Route::post('/{enquiry}/answer', 'answer')->middleware('throttle:ai');
            Route::post('/{enquiry}/lead', 'lead');
            Route::delete('/{enquiry}', 'destroy');
        });
    });
    Route::controller(LeadController::class)->group(function () {
        Route::get('/leads/tags', 'usedTags');
        Route::get('/leads/board', 'board');
        Route::get('/leads/weights', 'weights');
        Route::put('/leads/weights', 'saveWeights')->middleware('can.do:content.write');
        Route::get('/leads', 'index');
        Route::get('/leads/directory', 'directory');
        Route::get('/leads/export', 'export')->middleware('can.do:data.export');
        Route::get('/leads/results', 'results');
        Route::get('/leads/{lead}', 'show');
        Route::get('/icps', 'icps');
        Route::middleware('can.do:content.write')->group(function () {
            Route::post('/leads', 'store');
            Route::post('/leads/import', 'import');
            Route::post('/leads/search', 'search')->middleware('throttle:ai');
            Route::post('/leads/save', 'save');
            Route::post('/leads/many', 'many');
            Route::patch('/leads/{lead}', 'update');
            Route::put('/leads/{lead}/tags', 'tags');
            Route::post('/leads/{lead}/check', 'check');
            Route::post('/leads/{lead}/events', 'event');
            Route::put('/leads/{lead}/follow-up', 'followUp');
            Route::post('/leads/{lead}/crm', 'crm')->middleware(['feature:crm', 'throttle:20,1']);
            Route::post('/leads/{lead}/message', 'message')->middleware('throttle:ai');
            Route::post('/leads/{lead}/suppress', 'suppress');
            Route::delete('/leads/{lead}/mail', [MailboxController::class, 'cancel']);
            Route::post('/icps', 'saveIcp');
            Route::put('/icps/{icp}', 'saveIcp');
            Route::delete('/icps/{icp}', 'deleteIcp');
        });
    });
    Route::controller(ContactController::class)->prefix('customers')->middleware('can.do:content.write')->group(function () {
        Route::get('/', 'index');
        Route::get('/template', 'template');
        Route::middleware('can.do:stores.manage')->group(function () {
            Route::get('/export', 'export')->middleware('can.do:data.export');
            Route::post('/', 'save');
            Route::put('/{contact}', 'save');
            Route::post('/import', 'import');
            Route::post('/send', 'send');
            Route::post('/{contact}/unsubscribe', 'unsubscribe');
            Route::delete('/{contact}', 'destroy');
        });
    });
    Route::controller(ReturningController::class)->middleware('can.do:content.write')->group(function () {
        Route::middleware('feature:returning')->prefix('returning')->group(function () {
            Route::get('/', 'index');
            Route::get('/arrive', 'arrive');
            Route::post('/prepare', 'prepare')->middleware('throttle:ai');
            Route::post('/orders', 'orders')->middleware('can.do:stores.manage');
        });
        Route::middleware('feature:automails')->prefix('auto-mails')->group(function () {
            Route::get('/', 'automatic');
            Route::post('/{kind}/write', 'write')->middleware('throttle:ai')->whereIn('kind', array_keys(AutoMails::KINDS));
            Route::put('/{kind}', 'save')->middleware('can.do:approvals.review')->whereIn('kind', array_keys(AutoMails::KINDS));
        });
    });
    Route::controller(FileController::class)->prefix('files')->middleware('feature:files')->group(function () {
        Route::get('/', 'index');
        Route::middleware('can.do:content.write')->group(function () {
            Route::post('/', 'store')->middleware('throttle:60,1');
            Route::post('/banner', 'banner')->middleware('throttle:ai');
            Route::put('/{picture}', 'update');
            Route::delete('/{picture}', 'destroy');
        });
    });
    Route::controller(StudioController::class)->group(function () {
        Route::get('/content', 'index');
        Route::get('/content/calendar', 'calendar');
        Route::get('/content/ideas', 'ideas');
        Route::get('/content/{item}', 'show');
        Route::get('/content/{item}/video', 'watch');
        Route::post('/content/{item}/comments', 'comment')->middleware('throttle:30,1');
        Route::delete('/content/{item}/comments/{comment}', 'deleteComment')->whereNumber('comment');
        Route::get('/brand', 'brand');
        Route::get('/brand/words', 'words');
        Route::get('/brand/check', 'brandCheck')->middleware('feature:brandcheck');
        Route::get('/campaigns', 'campaigns');
        Route::get('/campaigns/{campaign}', 'campaign');
        Route::middleware('can.do:content.write')->group(function () {
            Route::post('/content', 'store')->middleware('throttle:ai');
            Route::put('/content/{item}', 'update');
            Route::post('/content/{item}/rewrite', 'rewrite')->middleware('throttle:ai');
            Route::post('/content/{item}/translate', 'translate')->middleware('throttle:ai');
            Route::post('/content/{item}/picture', 'picture')->middleware('throttle:ai');
            Route::post('/content/{item}/video', 'video')->middleware(['feature:video', 'throttle:200,1']);
            Route::post('/content/{item}/film', 'film')->middleware(['feature:film', 'throttle:ai']);
            Route::delete('/content/{item}/video', 'removeVideo');
            Route::post('/content/{item}/send', 'send');
            Route::post('/content/{item}/move', 'move');
            Route::post('/content/{item}/versions/{version}/restore', 'restore')->whereNumber('version');
            Route::post('/content/{item}/posted', 'posted');
            Route::delete('/content/{item}', 'destroy');
            Route::post('/content/{item}/rating', 'rate')->middleware('throttle:30,1');
            Route::post('/content/several', 'several')->middleware('throttle:ai');
            Route::put('/brand', 'saveBrand');
            Route::put('/brand/words', 'saveWords');
            Route::delete('/brand/remarks/{rating}', 'forgetRemark')->whereNumber('rating');
            Route::post('/campaigns', 'saveCampaign');
            Route::put('/campaigns/{campaign}', 'saveCampaign');
            Route::post('/campaigns/{campaign}/copy', 'copyCampaign');
            Route::delete('/campaigns/{campaign}', 'deleteCampaign');
        });
    });
    Route::controller(AutomationController::class)->prefix('automations')->group(function () {
        Route::get('/', 'index');
        Route::get('/runs', 'runs');
        Route::get('/{workflow}', 'show');
        Route::middleware('can.do:workflows.manage')->group(function () {
            Route::post('/', 'save');
            Route::post('/draft', 'draft')->middleware('throttle:ai');
            Route::post('/test', 'test');
            Route::post('/templates/{key}', 'useTemplate');
            Route::put('/{workflow}', 'save');
            Route::post('/{workflow}/status', 'status');
            Route::post('/{workflow}/address', 'address')->middleware('feature:hooks');
            Route::post('/{workflow}/better', 'better')->middleware('throttle:ai');
            Route::post('/{workflow}/versions/{version}/restore', 'restore')->whereNumber('version');
            Route::delete('/{workflow}/draft', 'dropDraft');
            Route::post('/{workflow}/run', 'run');
            Route::post('/runs/{run}/retry', 'retry');
            Route::delete('/{workflow}', 'destroy');
        });
    });
    Route::controller(ExperimentController::class)->prefix('experiments')->group(function () {
        Route::get('/', 'index');
        Route::middleware('can.do:content.write')->group(function () {
            Route::post('/', 'store');
            Route::post('/suggest', 'suggest')->middleware('throttle:ai');
            Route::post('/{experiment}/start', 'start');
            Route::post('/{experiment}/finish', 'finish');
            Route::delete('/{experiment}', 'destroy');
        });
    });
    Route::controller(SplitTestController::class)->middleware('feature:splits')->prefix('split-tests')->group(function () {
        Route::get('/', 'index');
        Route::get('/product/{product}', 'product');
        Route::get('/{test}', 'show');
        Route::post('/', 'store')->middleware('can.do:content.write');
        Route::delete('/{test}', 'destroy')->middleware('can.do:content.write');
        // This changes what customers see.
        Route::post('/{test}/start', 'start')->middleware('can.do:approvals.review');
        Route::post('/{test}/end', 'end')->middleware('can.do:approvals.review');
    });
    Route::controller(SupportController::class)->group(function () {
        Route::get('/requests', 'index');
        Route::post('/requests', 'store')->middleware('throttle:10,1');
        Route::post('/feedback', 'feedback')->middleware('throttle:10,1');
        Route::post('/feedback/later', 'feedbackLater');
        Route::get('/search', 'search');
    });
    Route::controller(ClientController::class)->prefix('clients')->middleware('can.do:workspace.manage')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::put('/brand', 'brand');
        Route::post('/{client}/join', 'join');
        Route::put('/{client}/limit', 'limit');
        Route::get('/report', 'report');
        Route::get('/report/export', 'exportReport')->middleware('can.do:data.export');
    });
    Route::controller(WorkspaceController::class)->prefix('workspace')->group(function () {
        Route::get('/', 'show');
        Route::get('/members', 'members');
        Route::get('/billing', 'billing');
        Route::get('/receipts/{kind}/{id}', 'receipt')->whereNumber('id')->middleware('can.do:workspace.manage');
        Route::get('/activity', 'activity')->middleware('can.do:audit.view');
        Route::get('/export', 'export')->middleware('can.do:workspace.manage');
        Route::patch('/', 'update')->middleware('can.do:workspace.manage');
        Route::patch('/kind', 'kind')->middleware('can.do:content.write');
        Route::delete('/', 'destroy');
        Route::middleware('can.do:members.manage')->group(function () {
            Route::post('/invitations', 'invite')->middleware('throttle:30,60,invite');
            Route::delete('/invitations/{invitation}', 'cancelInvite');
            Route::patch('/members/{user}', 'updateMember');
            Route::put('/members/{user}/credits', 'memberLimit');
            Route::put('/members/{user}/abilities', 'memberAbilities');
            Route::delete('/members/{user}', 'removeMember');
        });
    });
});

/* ---------- super admin ---------- */
Route::prefix('admin')->group(function () use ($twoFactor) {
    Route::middleware('throttle:auth')->group(function () {
        Route::post('/login', [Admin\AccountController::class, 'login']);
        Route::post('/login/code', [Admin\AccountController::class, 'code']);
    });
    Route::middleware(['auth:admin', 'super'])->group(function () use ($twoFactor) {
        $twoFactor();
        Route::controller(Admin\AccountController::class)->group(function () {
            Route::get('/me', 'me');
            Route::post('/logout', 'logout');
            Route::put('/password', 'password');
            Route::get('/admins', 'admins');
            Route::post('/admins', 'saveAdmin');
            Route::put('/admins/{admin}', 'saveAdmin');
            Route::get('/users', 'users');
            Route::post('/users/{user}/reset-two-factor', 'resetTwoFactor');
        });
        Route::controller(Admin\PlatformController::class)->group(function () {
            Route::get('/overview', 'overview');
            Route::get('/business', 'business');
            Route::put('/business/costs', 'saveCost');
            Route::get('/costs', 'costs');
            Route::get('/costs/export', 'exportCosts');
            Route::get('/features', 'features');
            Route::put('/features/{tenant}', 'customerFeature');
            Route::post('/stop', 'stopAll');
            Route::get('/feedback', 'feedback');
            Route::get('/reliability', 'reliability');
            Route::get('/text-quality', 'texts');
            Route::get('/server', 'server');
            Route::get('/settings', 'settings');
            Route::put('/settings/{group}', 'saveSettings');
            Route::post('/test/{what}', 'test')->whereIn('what', ['search', 'directory']);
            Route::get('/plans', 'plans');
            Route::post('/plans', 'savePlan');
            Route::put('/plans/{plan}', 'savePlan');
            Route::get('/activity', 'activity');
        });
        Route::controller(Admin\ProviderController::class)->prefix('providers/{kind}')->whereIn('kind', ['ai', 'mail', 'image', 'video'])->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'save');
            Route::post('/test', 'test');
            Route::post('/test-all', 'testAll');
            Route::put('/order', 'order');
            Route::put('/{provider}', 'save')->whereNumber('provider');
            Route::post('/{provider}/check', 'check')->whereNumber('provider');
            Route::post('/{provider}/toggle', 'toggle')->whereNumber('provider');
            Route::delete('/{provider}', 'destroy')->whereNumber('provider');
        });
        Route::controller(Admin\ErrorController::class)->group(function () {
            Route::get('/errors', 'index');
            Route::post('/errors/solve/{error?}', 'solve')->whereNumber('error');
            Route::post('/browser-errors', 'browser')->middleware('throttle:10,1');
            Route::get('/failed-jobs', 'jobs');
            Route::post('/failed-jobs/again/{id?}', 'again')->whereNumber('id');
            Route::delete('/failed-jobs/{id?}', 'remove')->whereNumber('id');
        });
        Route::controller(Admin\LegalController::class)->prefix('legal')->group(function () {
            Route::get('/', 'index');
            Route::get('/{text}', 'version')->whereNumber('text');
            Route::post('/{kind}', 'publish')->whereIn('kind', Legal::KINDS);
        });
        Route::get('/requests', [Admin\RequestController::class, 'index']);
        Route::post('/requests/{id}/answer', [Admin\RequestController::class, 'answer'])->whereNumber('id');
        Route::controller(Admin\PlatformRuleController::class)->prefix('platform-rules')->whereNumber('rule')->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'save');
            Route::put('/{rule}', 'save');
            Route::delete('/{rule}', 'destroy');
        });
        Route::controller(Admin\AnnouncementController::class)->prefix('announcements')->group(function () {
            Route::get('/', 'index');
            Route::get('/reach', 'reach');
            Route::post('/', 'save');
            Route::put('/{announcement}', 'save');
            Route::post('/{announcement}/withdraw', 'withdraw');
        });
        Route::controller(Admin\WorkspaceController::class)->group(function () {
            Route::get('/workspaces', 'index');
            Route::get('/workspaces/export', 'export');
            Route::post('/workspaces/{tenant}/notes', 'saveNote');
            Route::put('/workspaces/{tenant}/notes/{note}', 'saveNote');
            Route::delete('/workspaces/{tenant}/notes/{note}', 'deleteNote');
            Route::get('/workspaces/{tenant}', 'show');
            Route::post('/workspaces/{tenant}/status', 'status');
            Route::put('/workspaces/{tenant}/trial', 'trial');
            Route::post('/workspaces/{tenant}/payments', 'savePayment');
            Route::put('/workspaces/{tenant}/payments/{payment}', 'savePayment');
            Route::post('/workspaces/{tenant}/payments/{payment}/void', 'voidPayment');
            Route::post('/workspaces/{tenant}/topups', 'saveTopup');
            Route::post('/workspaces/{tenant}/topups/{topup}/void', 'voidTopup');
            Route::get('/workspaces/{tenant}/receipts/{kind}/{id}', 'showReceipt')->whereNumber('id');
            Route::get('/topups', 'topups');
            Route::get('/payments', 'payments');
            Route::get('/payments/export', 'exportPayments');
        });
    });
});
