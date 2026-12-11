<?php

namespace Aptic\Concorde\Http\Controllers;

use Aptic\Concorde\Models\BaseUser;
use Exception;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use ReflectionException;

class LoginController extends Controller {
  public function me() {
    $authUser = Auth::user();

    try {
      $authUser = App::call("\App\Http\Controllers\CustomLoginController@me", ['authUser' => $authUser]);
    } catch (ReflectionException $re) {
      // Use defaults
    }

    return response($authUser, 200);
  }

  public function getAuthUser(Request $request) {
    $user = $request->user();
    return $user;
  }

  public function login(Request $request) {
    $credentials = $this->passwordGrantCredentials();
    if ($credentials === null) {
      abort(503, 'Login is temporarily unavailable.');
    }

    $passportData = [
      "username" => $request->username,
      "password" => $request->password,
      ...$credentials,
      "grant_type" => "password"
    ];

    $loginField = "email";
    $loginRequest = Request::create("/oauth/token", "POST", $passportData);
    $response = app()->handle($loginRequest);

    switch ($response->getStatusCode()) {
      case 500:
        return $response;
        break;

      case 401:
      case 400:
        return response("wrong-credentials", 401);
        break;

      case 200:
        $tokens = json_decode($response->getContent());

        $user = BaseUser::where($loginField, $request->username)
           ->with([
             'role'
           ])
           ->first();

        $token = $tokens->access_token;

        $loginResult = 200;
        $loginData = [
          "user" => $user,
          "token" => $token,
        ];

        try {
          $result = App::call("\App\Http\Controllers\CustomLoginController@postLogin", [
            "user" => $user,
            "token" => $token,
          ]);

          $loginData = $result['data'];
          $loginResult = $result['result'];
        } catch (ReflectionException $re) {
          Log::info("\App\Http\Controllers\CustomLoginController@postLogin does not exists, skipping...");
        }

        return response($loginData, $loginResult);
    }
  }

  private function passwordGrantCredentials(): ?array
  {
    $provider = config('auth.guards.api.provider');
    $model = Passport::client();
    $connection = $model->getConnection();
    $schema = $connection->getSchemaBuilder();
    $clients = $model->newQuery()->where('revoked', false);

    if ($schema->hasTable('concorde_password_grant_clients')) {
      $managed = $connection->table('concorde_password_grant_clients')->where('provider', $provider)->first();
      if ($managed) {
        $client = $clients->where('provider', $provider)->find($managed->client_id);
        if (!$client?->hasGrantType('password') || !$client->confidential()) {
          return null;
        }

        return [
          'client_id' => $client->getKey(),
          'client_secret' => Crypt::decryptString($managed->encrypted_secret),
        ];
      }
    }

    if (!$schema->hasColumn($model->getTable(), 'password_client')) {
      return null;
    }

    // Older installs stored the first-party password client's secret directly.
    $legacy = $clients->where('password_client', true)
      ->where(fn ($query) => $query->where('provider', $provider)->orWhereNull('provider'))
      ->orderBy($model->getKeyName())->get()
      ->first(fn (Client $client) => $client->hasGrantType('password')
        && $client->confidential() && password_get_info($client->secret)['algo'] === null);

    return $legacy ? ['client_id' => $legacy->getKey(), 'client_secret' => $legacy->secret] : null;
  }

  /*
  public function resetPassword(Request $request) {
    $email = $request->email;

    if (!$email) {
      return response([
        "code" => "username_not_sent"
      ], 500);
    }

    $user = User::where("matricola", $email)->first();

    if (!$user) {
      return response([
          "code" => "user_not_found"
        ], 404);
    }

    // Change password for this user

    // Generate new alphanumeric password
    $newRandomPassword = $this->generateRandomString(16);

    $user->password = Hash::make($newRandomPassword);

    // Revoke all users tokens
    foreach ($user->tokens as $token) {
      $token->revoke();
    }

    // The user is set as not active so that
    // he can change the password
    $user->active = false;

    $user->save();

    $context = [
      "username" => $user->matricola,
      "password" => $newRandomPassword
    ];

    $mail = new NotificationMail($context, "recover_password");

    MailWrapper::send($user->email, $mail);

    // Send mail with new credentials
    return response($newRandomPassword, 200);
  }

  private function generateRandomString($length = 10) {
    $characters =
      '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $charactersLength = strlen($characters);
    $randomString = '';
    for ($i = 0; $i < $length; $i++) {
      $randomString .= $characters[rand(0, $charactersLength - 1)];
    }
    return $randomString;
  }

  public function uploadUserAvatar(Request $request) {
    try {
      if (!$request->hasFile("avatar")) {
        return response("NO_AVATAR", 200);
      }

      if (!isset($request->userId)) {
        throw new Exception("missing_user_id");
      }

      $userId = $request->userId;

      $image = $request->file('avatar');

      $fileName =
        $userId . "_" . time() . '.' . $image->getClientOriginalExtension();

      //dd();
      Storage::put(
        'avatars/' . $fileName,
        file_get_contents($image)
      );

      $user = User::find($request->userId);

      $user->avatar = $fileName;

      $user->save();

      return response($fileName, 201);
    } catch (Exception $e) {
      return response( [
        "error" => $e->getMessage(),
        "line" => $e->getLine(),
        "file" => $e->getFile(),
        "trace" => $e->getTrace()
      ],
        500);
    }
  }
  */
}
