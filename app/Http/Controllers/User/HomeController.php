<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Models\PostShare;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\QueryException;
use Exception;


class HomeController extends Controller
{
    public function index(): JsonResponse
    {
        try{
            $user = Auth::user();

            $topScore = Post::where('user_id', $user->id)->where('is_trophy', true)->where('ref_id', null)->where('is_delete', false)->excludeRescoreVersions()->orderBy('score', 'desc')->value('score');
            $shared = PostShare::where('user_id', $user->id)->count();
            $trophyRoom = Post::where('user_id', $user->id)->where('is_trophy', true)->where('ref_id', null)->where('is_delete', false)->excludeRescoreVersions()->count();

            $data = [
                'TopScore' => $topScore ?? 0,
                'Shared' => $shared ?? 0,
                'TrophyRoom' => $trophyRoom ?? 0,
            ];

            $recentPosts = Post::where('user_id', $user->id)
                ->orderBy('created_at', 'desc')
                ->where('ref_id', null)
                ->where('is_delete', false)
                ->where('is_public', false)
                ->excludeRescoreVersions()
                ->take(5)
                ->get();

            $communityPosts = Post::orderBy('created_at', 'desc')
                ->where('ref_id', null)
                ->where('is_delete', false)
                ->where('is_public', true)
                ->excludeRescoreVersions()
                ->take(5)
                ->get();

            
            return response()->json(['stats' => $data, 'recentPosts' => $recentPosts, 'communityPosts' => $communityPosts], 200);

        }catch(QueryException $e){
            return response()->json(['error' => $e->getMessage()], 500);
        }
        catch(Exception $e){
            return response()->json(['error' => $e->getMessage()], 500);
        }

    }

    public function recent(Request $request): JsonResponse
    {
        try{
            $user = Auth::user();

            $page = $request->query('page', 1);
            $perPage = $request->query('per_page', 200);

            $posts = Post::select('posts.*', 'users.full_name', 'users.avatar')
                ->join('users', 'users.id', '=', 'posts.user_id')->orderBy('created_at', 'desc')
                ->where('posts.user_id', $user->id)
                ->where('posts.is_delete', false)
                ->where('posts.ref_id', null)
                ->excludeRescoreVersions()
                ->paginate($perPage, ['*'], 'page', $page);
            return response()->json($posts);
        }catch(QueryException $e){
            return response()->json(['error' => $e->getMessage()], 500);
        }
        catch(Exception $e){
            return response()->json(['error' => $e->getMessage()], 500);
        }

    }


    public function leaderboard(Request $request):JsonResponse
    {
        try{
            $page = $request->query('page', 1);
            $perPage = $request->query('per_page', 200);

            $leaderboard = Post::select('posts.*', 'users.full_name', 'users.avatar')
                ->join('users', 'users.id', '=', 'posts.user_id')->orderBy('posts.score', 'desc')
                ->where('posts.is_delete', false)
                ->where('posts.ref_id', null)
                ->where('posts.is_trophy', true)
                ->excludeRescoreVersions()
                ->paginate($perPage, ['*'], 'page', $page);
            return response()->json($leaderboard);
        }catch(QueryException $e){
            return response()->json(['error' => $e->getMessage()], 500);
        }
        catch(Exception $e){
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    public function Home(): JsonResponse
    {
        try{
            $user = Auth::user();

            // latest 5 posts
            $latestPosts = Post::orderBy('created_at', 'desc')
                ->where('ref_id', null)
                ->where('is_delete', false)
                ->where('is_public', true)
                ->where('user_id', $user->id)
                ->excludeRescoreVersions()
                ->take(5)
                ->get();

            // latest 5 community posts
            $latestCommunityPosts = Post::orderBy('created_at', 'desc')
                ->where('ref_id', null)
                ->where('is_delete', false)
                ->where('is_public', true)
                ->excludeRescoreVersions()
                ->take(5)
                ->get();

            // top 5 high score posts
            $topHighScorePosts = Post::orderBy('score', 'desc')
                ->where('ref_id', null)
                ->where('is_delete', false)
                ->where('is_public', true)
                ->where('user_id', $user->id)
                ->excludeRescoreVersions()
                ->take(5)
                ->get();

            // Leaderboard rank from this user's best trophy post score.
            // Same filters as leaderboard(): higher scores sit above, ties share a rank.
            // Example: scores 336, 335, 333 → the 335 post is rank 2.
            $userBestScore = Post::where('user_id', $user->id)
                ->where('is_delete', false)
                ->where('ref_id', null)
                ->where('is_trophy', true)
                ->excludeRescoreVersions()
                ->max('score');

            $rank = null;
            if ($userBestScore !== null) {
                $rank = Post::where('is_delete', false)
                    ->where('ref_id', null)
                    ->where('is_trophy', true)
                    ->excludeRescoreVersions()
                    ->where('score', '>', $userBestScore)
                    ->count() + 1;
            }

            return response()->json([
                'latestPosts' => $latestPosts,
                'latestCommunityPosts' => $latestCommunityPosts,
                'topHighScorePosts' => $topHighScorePosts,
                'rank' => $rank,
            ]);

        }catch(QueryException $e){
            return response()->json(['error' => $e->getMessage()], 500);
        }
        catch(Exception $e){
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }
}
