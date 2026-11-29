<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Message;
use Illuminate\Http\Request;

class MessageController extends Controller
{
   public function store(Request $request)
{

    $validated = $request->validate([
        'nom' => 'required|string|max:100',
        'email' => 'required|email|max:150',
        'sujet' => 'required|string|max:150',
        'message' => 'required|string|max:1000',
    ]);

    $message = Message::create($validated);

    return response()->json([
        'success' => true,
        'message' => 'Message reçu avec succès.',
        'data' => $message
    ], 201);
}
//
public function index()
{
    $messages = Message::orderBy('created_at', 'desc')->get();

    return response()->json([
        'success' => true,
        'message' => 'Liste des messages récupérée avec succès.',
        'data' => $messages
    ], 200);
}


}
