from django.shortcuts import render

# Create your views here.


from django.http import HttpResponse
import json

from django.views.decorators.csrf import csrf_exempt 


from sklearn.feature_extraction.text import TfidfVectorizer
from sklearn.ensemble import RandomForestClassifier
from sklearn.metrics import accuracy_score


from sklearn.neighbors import KNeighborsClassifier

from transformers import RagTokenizer, RagRetriever, RagTokenForGeneration
import torch

from bot.models import ChatBot


def exemple_train():

	""" Question réponse """

	# Exemple de données
	#questions = ["Quel est le capital de la France?", "Qui est l'auteur de Romeo et Juliette?", "Quelle est la couleur du ciel?"]
	#mots_cles = ["ville", "écrivain", "couleur"]

	# Réponses correspondantes
	#reponses = ["Paris", "William Shakespeare", "bleu"]

	# Vectorisation des mots-clés
	#vectorizer = TfidfVectorizer()
	#X = vectorizer.fit_transform(questions)

	# Entraînement du modèle
	#clf = RandomForestClassifier()
	#clf.fit(X, mots_cles)

	#return clf, vectorizer, mots_cles, reponses



	""" Liste mot clé """

	mots_cles = [
	    ["achat", "commande", "produit"],
	    ["livraison", "expédition", "délai"],
	    ["paiement", "carte bancaire", "moyen de paiement"]
	]
	reponses = [
	    "Vous pouvez passer une commande sur notre site web.",
	    "La livraison de nos produits est assurée dans un délai de 3 à 5 jours ouvrables.",
	    "Nous acceptons les paiements par carte bancaire, PayPal et virement bancaire."
	]


	""" Pour un arbre de décision en entrée, construire mots_cles et reponses """


	arbre_decision = { 
	    "lunette": {
	        "21": {
	            "type": "Quel type de lunette ?"
	        },
	        "autre_mot_cle": {
	            "autre_sous_mot_cle": {
	                "dernier_mot_cle": "Réponse finale"
	            }
	        },
	        "io": {
	            "autre_sous_mot_cle_2": {
	                "dernier_mot_cle_2": "Réponse finale 2"
	            }
	        }
	    }
	}

	mots_cles, reponses = [], []

	def parcourir_arbre(arbre, mots_cles, reponses, chemin=[]):
		for mot_cle, sous_arbre in arbre.items():
			nouveau_chemin = chemin + [mot_cle]
			if isinstance(sous_arbre, dict):
				mots_cles, reponses = parcourir_arbre(sous_arbre, mots_cles, reponses, nouveau_chemin)
			else:
				mots_cles.append(nouveau_chemin)
				reponses.append(sous_arbre)
		return mots_cles, reponses


	mots_cles, reponses = parcourir_arbre(arbre_decision, mots_cles, reponses)

	#mots_cles = [['lunette', '21', 'type'], ['autre_mot_cle', 'autre_sous_mot_cle', 'dernier_mot_cle'], ['io', 'autre_sous_mot_cle_2', 'dernier_mot_cle_2']]
	#reponses = ['Quel type de lunette ?', 'Réponse finale', 'Réponse finale 2']


	# Vectorisation des mots-clés
	vectorizer = TfidfVectorizer()
	tableau_mots_cles = [' '.join(r) for r in mots_cles]
	X_train = vectorizer.fit_transform(tableau_mots_cles)
	# Entraînement du modèle de classification
	knn = KNeighborsClassifier(n_neighbors=1)
	knn.fit(X_train, reponses)

	return vectorizer, knn


### pour ajouter des nouveaux mots clés, ik faut les ajoutés aux anciens et relancer l'apprentissage



def get_response(message):


	""" Question réponse """

	#clf, vectorizer, mots_cles, reponses = exemple_train()
	#nouveau_X = vectorizer.transform([message])
	#mot_cle_predit = clf.predict(nouveau_X)[0]

	# Trouver la réponse correspondant au mot-clé prédit
	#reponse_predite = reponses[mots_cles.index(mot_cle_predit)]

	#return reponse_predite


	""" Liste de mot clés """
	vectorizer, knn = exemple_train()

	mot_cle_vectorized = vectorizer.transform(message.split(" "))
	reponse = knn.predict(mot_cle_vectorized)

	return reponse[0]



@csrf_exempt  # Ajout du décorateur
def webhook(request):
    if request.method == 'GET':
        # Vérifiez le token de vérification pour valider votre webhook
        VERIFY_TOKEN = "votre_token_de_verification"
        mode = request.GET.get('hub.mode')
        token = request.GET.get('hub.verify_token')
        challenge = request.GET.get('hub.challenge')

        if mode and token:
            if mode == 'subscribe' and token == VERIFY_TOKEN:
                return HttpResponse(challenge, content_type='text/plain', status=200)
            else:
                return HttpResponse('Token de vérification invalide', status=403)
        else:
            return HttpResponse('Méthode GET invalide', status=405)
    elif request.method == 'POST':
        # Traitement des messages reçus
        data = json.loads(request.body.decode('utf-8'))
        if data["object"] == "page":
            for entry in data["entry"]:
                for messaging_event in entry["messaging"]:
                    sender_id = messaging_event["sender"]["id"]
                    recipient_id = messaging_event["recipient"]["id"]
                    if messaging_event.get("message"):
                        message_text = messaging_event["message"]["text"]
                        #message = get_response(message_text)

                        bot = ChatBot()



                        message = bot.rag_chain.invoke(message_text)

                        print(bot.rag_chain)


                        message = send_message(sender_id, "Vous avez dit: " + message_text + "\n Réponse : " + message)
        return HttpResponse(json.dumps(message), content_type='application/json', status=200)
    else:
        return HttpResponse('Méthode non autorisée', status=405)

def send_message(recipient_id, message_text):
    # Envoyer un message à l'utilisateur
    ACCESS_TOKEN = "votre_token_d'acces"
    url = "https://graph.facebook.com/v13.0/me/messages?access_token=" + ACCESS_TOKEN
    data = {
        "recipient": {"id": recipient_id},
        "message": {"text": message_text}
    }
    # HERE à adapter à messenger
    #response = requests.post(url, json=data)
    #return response
    return data




